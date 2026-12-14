<?php

declare(strict_types=1);

namespace App\Modules\QualityControl;

use App\Modules\Foundation\Http\ApiResponse;
use App\Modules\Organizations\DirectoryAccess;
use App\Modules\Recordings\QaEvaluationWriter;
use App\Modules\Recordings\QaScore;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * QA review lifecycle on top of the existing recordings, templates and weighted evaluations.
 * assigned -> submitted (evaluator) -> approved (a different approver, with a QC code) -> acknowledged (agent),
 * or approved -> disputed (agent) -> closed (a resolver other than the evaluator). A submitted review can be
 * returned for rework. Every step is written to qa_review_events and the audit trail.
 */
final class QaReviewController
{
    public function __construct(private readonly DirectoryAccess $access, private readonly QaEvaluationWriter $writer) {}

    public function index(QualityControlRequest $request, int $organization): JsonResponse
    {
        $actor = $request->user();
        DirectoryAccess::scope($actor, $organization);
        $query = DB::table('qa_reviews')->where('organization_id', $organization)
            ->when($request->query('state'), fn ($q, $state) => $q->where('state', $state))
            ->when($request->query('mine') === '1', fn ($q) => $q->where('assigned_to', $actor->getKey()));
        $page = $query->orderByDesc('id')->paginate($request->integer('per_page', 25));

        return ApiResponse::page($request, $page, fn (object $row): array => $this->describe($row, false));
    }

    public function show(QualityControlRequest $request, int $organization, int $review): JsonResponse
    {
        DirectoryAccess::scope($request->user(), $organization);
        $row = $this->find($organization, $review);

        return ApiResponse::success($request, $this->describe($row, true));
    }

    /** The agent's own results. Work in progress stays hidden until a review is approved. */
    public function mine(QualityControlRequest $request, int $organization): JsonResponse
    {
        $actor = $request->user();
        DirectoryAccess::scope($actor, $organization, 'useSoftphone');
        $page = DB::table('qa_reviews')->where('organization_id', $organization)->where('agent_user_id', $actor->getKey())
            ->whereIn('state', ['approved', 'acknowledged', 'disputed', 'closed'])
            ->orderByDesc('id')->paginate($request->integer('per_page', 25));

        return ApiResponse::page($request, $page, fn (object $row): array => $this->describe($row, true, true));
    }

    public function store(QualityControlRequest $request, int $organization): JsonResponse
    {
        $data = $this->access->change($request, $organization, 'manage', 'qa.review.created', function () use ($request, $organization): array {
            $input = $request->validated();
            $this->member($organization, $input['assigned_to'], 'assigned_to');
            if (($input['agent_user_id'] ?? null) !== null) {
                $this->member($organization, $input['agent_user_id'], 'agent_user_id');
            }
            foreach (['recording_metadata' => 'recording_id', 'qa_templates' => 'template_id'] as $table => $field) {
                if (! DB::table($table)->where('organization_id', $organization)->where('id', $input[$field])->exists()) {
                    throw ValidationException::withMessages([$field => ['Choose an item that belongs to this organization.']]);
                }
            }
            $id = DB::table('qa_reviews')->insertGetId(['organization_id' => $organization, 'recording_id' => $input['recording_id'],
                'template_id' => $input['template_id'], 'assigned_to' => $input['assigned_to'], 'agent_user_id' => $input['agent_user_id'] ?? null,
                'state' => 'assigned', 'created_at' => now(), 'updated_at' => now()]);
            $this->event($organization, $id, $request->user()->getKey(), 'created', null, 'assigned');

            return $this->describe($this->find($organization, $id), true);
        });

        return ApiResponse::success($request, $data, 201);
    }

    public function submit(QualityControlRequest $request, int $organization, int $review): JsonResponse
    {
        return $this->step($request, $organization, $review, 'view', 'submit', ['assigned'], 'submitted', function (object $row) use ($request, $organization): array {
            abort_unless($row->assigned_to === $request->user()->getKey(), 403);
            $template = DB::table('qa_templates')->where('organization_id', $organization)->where('id', $row->template_id)->firstOrFail();
            $evaluation = $this->writer->write($organization, (int) $row->recording_id, $template, $request->user()->getKey(),
                $request->validated('scores'), $request->integer('base_revision'));

            return ['evaluation_id' => $evaluation, 'submitted_at' => now()];
        });
    }

    public function return(QualityControlRequest $request, int $organization, int $review): JsonResponse
    {
        return $this->step($request, $organization, $review, 'manage', 'return', ['submitted'], 'assigned', function (object $row) use ($request): array {
            $this->notTheEvaluator($row, $request);

            return ['evaluation_id' => null, 'submitted_at' => null];
        }, $request->validated('note'));
    }

    public function approve(QualityControlRequest $request, int $organization, int $review): JsonResponse
    {
        return $this->step($request, $organization, $review, 'manage', 'approve', ['submitted'], 'approved', function (object $row) use ($request, $organization): array {
            $this->notTheEvaluator($row, $request);
            $code = DB::table('qc_codes')->where('organization_id', $organization)->where('id', $request->integer('qc_code_id'))->whereNull('archived_at')->first();
            if ($code === null) {
                throw ValidationException::withMessages(['qc_code_id' => ['Choose an active QC code of this organization.']]);
            }

            return ['qc_code_id' => $code->id, 'approved_by' => $request->user()->getKey(), 'approved_at' => now()];
        }, $request->validated('note'));
    }

    public function acknowledge(QualityControlRequest $request, int $organization, int $review): JsonResponse
    {
        return $this->step($request, $organization, $review, 'useSoftphone', 'acknowledge', ['approved'], 'acknowledged', function (object $row) use ($request): array {
            $this->isTheAgent($row, $request);

            return ['acknowledged_at' => now()];
        });
    }

    public function dispute(QualityControlRequest $request, int $organization, int $review): JsonResponse
    {
        return $this->step($request, $organization, $review, 'useSoftphone', 'dispute', ['approved'], 'disputed', function (object $row) use ($request): array {
            $this->isTheAgent($row, $request);

            return ['dispute_reason' => trim($request->validated('reason')), 'disputed_at' => now()];
        }, $request->validated('reason'));
    }

    public function resolve(QualityControlRequest $request, int $organization, int $review): JsonResponse
    {
        return $this->step($request, $organization, $review, 'manage', 'resolve', ['disputed'], 'closed', function (object $row) use ($request): array {
            $this->notTheEvaluator($row, $request);

            return ['resolution' => $request->validated('resolution'), 'closed_at' => now()];
        }, $request->validated('note'));
    }

    /** A coaching note. The evaluator or a manager may add one in any state; only shared notes reach the agent. */
    public function note(QualityControlRequest $request, int $organization, int $review): JsonResponse
    {
        $data = $this->access->change($request, $organization, 'view', 'qa.review.note', function () use ($request, $organization, $review): array {
            $row = $this->find($organization, $review, true);
            $actor = $request->user();
            abort_unless($row->assigned_to === $actor->getKey() || $actor->hasPermission('recordings.manage', $organization), 403);
            $this->event($organization, $review, $actor->getKey(), 'coaching_note', $row->state, $row->state, $request->validated('note'), (bool) $request->validated('shared', false));

            return $this->describe($this->find($organization, $review), true);
        });

        return ApiResponse::success($request, $data, 201);
    }

    /** @param list<string> $from */
    private function step(QualityControlRequest $request, int $organization, int $review, string $ability, string $action, array $from, string $to, callable $apply, ?string $note = null): JsonResponse
    {
        $data = $this->access->change($request, $organization, $ability, 'qa.review.'.$action, function () use ($request, $organization, $review, $action, $from, $to, $apply, $note): array {
            $row = $this->find($organization, $review, true);
            if (! in_array($row->state, $from, true)) {
                throw new ConflictHttpException('This review is '.$row->state.' and cannot be '.$action.'d.');
            }
            $changes = $apply($row) + ['state' => $to, 'updated_at' => now()];
            DB::table('qa_reviews')->where('id', $review)->update($changes);
            $this->event($organization, $review, $request->user()->getKey(), $action, $row->state, $to, $note);

            return $this->describe($this->find($organization, $review), true);
        });

        return ApiResponse::success($request, $data);
    }

    private function notTheEvaluator(object $row, QualityControlRequest $request): void
    {
        if ($row->assigned_to === $request->user()->getKey()) {
            throw new ConflictHttpException('A different person must review work done by the evaluator.');
        }
    }

    private function isTheAgent(object $row, QualityControlRequest $request): void
    {
        if ($row->agent_user_id === null || $row->agent_user_id !== $request->user()->getKey()) {
            throw new NotFoundHttpException();
        }
    }

    private function member(int $organization, int $user, string $field): void
    {
        if (! DB::table('organization_memberships')->where('organization_id', $organization)->where('user_id', $user)->exists()) {
            throw ValidationException::withMessages([$field => ['Choose a member of this organization.']]);
        }
    }

    private function find(int $organization, int $review, bool $lock = false): object
    {
        $query = DB::table('qa_reviews')->where('organization_id', $organization)->where('id', $review);
        $row = ($lock ? $query->lockForUpdate() : $query)->first() ?? throw new NotFoundHttpException();
        $row->assigned_to = (int) $row->assigned_to;
        $row->agent_user_id = $row->agent_user_id === null ? null : (int) $row->agent_user_id;

        return $row;
    }

    private function event(int $organization, int $review, int $actor, string $action, ?string $from, ?string $to, ?string $note = null, bool $shared = false): void
    {
        DB::table('qa_review_events')->insert(['organization_id' => $organization, 'review_id' => $review, 'actor_id' => $actor,
            'action' => $action, 'from_state' => $from, 'to_state' => $to, 'note' => $note === null ? null : trim($note), 'shared' => $shared, 'created_at' => now()]);
    }

    /** @return array<string, mixed> */
    private function describe(object $row, bool $detail, bool $agentView = false): array
    {
        $out = [
            'id' => (int) $row->id, 'recording_id' => (int) $row->recording_id, 'template_id' => (int) $row->template_id,
            'assigned_to' => (int) $row->assigned_to, 'agent_user_id' => $row->agent_user_id === null ? null : (int) $row->agent_user_id,
            'state' => $row->state, 'qc_code_id' => $row->qc_code_id === null ? null : (int) $row->qc_code_id,
            'resolution' => $row->resolution, 'dispute_reason' => $row->dispute_reason,
            'submitted_at' => self::time($row->submitted_at), 'approved_at' => self::time($row->approved_at),
            'acknowledged_at' => self::time($row->acknowledged_at), 'disputed_at' => self::time($row->disputed_at), 'closed_at' => self::time($row->closed_at),
        ];
        if (! $detail) {
            return $out;
        }
        $out['qc_code'] = $row->qc_code_id === null ? null : DB::table('qc_codes')->where('id', $row->qc_code_id)->first(['code', 'name', 'outcome']);
        $out['score'] = $this->score($row);
        $events = DB::table('qa_review_events')->where('review_id', $row->id)->when($agentView, fn ($q) => $q->where(fn ($w) => $w->where('shared', true)->orWhereIn('action', ['dispute', 'resolve'])))
            ->orderBy('id')->get(['id', 'actor_id', 'action', 'from_state', 'to_state', 'note', 'shared', 'created_at']);
        $out['events'] = $events->map(fn (object $e): array => ['id' => (int) $e->id, 'actor_id' => (int) $e->actor_id, 'action' => $e->action, 'from_state' => $e->from_state,
            'to_state' => $e->to_state, 'note' => $e->note, 'shared' => (bool) $e->shared, 'at' => self::time($e->created_at)])->all();

        return $out;
    }

    /** @return array<string, mixed>|null */
    private function score(object $row): ?array
    {
        if ($row->evaluation_id === null) {
            return null;
        }
        $evaluation = DB::table('qa_evaluations')->find($row->evaluation_id);
        $template = DB::table('qa_templates')->find($row->template_id);
        if ($evaluation === null || $template === null) {
            return null;
        }

        return QaScore::evaluate(json_decode($template->criteria, true, flags: JSON_THROW_ON_ERROR),
            $template->weights ? json_decode($template->weights, true, flags: JSON_THROW_ON_ERROR) : null,
            $template->critical ? json_decode($template->critical, true, flags: JSON_THROW_ON_ERROR) : null,
            json_decode($evaluation->scores, true, flags: JSON_THROW_ON_ERROR));
    }

    private static function time(?string $value): ?string
    {
        return $value === null ? null : CarbonImmutable::parse($value)->utc()->toISOString();
    }
}
