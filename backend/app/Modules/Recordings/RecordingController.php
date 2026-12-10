<?php

declare(strict_types=1);

namespace App\Modules\Recordings;

use App\Modules\Foundation\Http\ApiResponse;
use App\Modules\Foundation\Http\DateWindow;
use App\Modules\Identity\AuditTrail;
use App\Modules\Organizations\DirectoryAccess;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class RecordingController
{
    public function __construct(private DirectoryAccess $access, private PrivatePlayback $playback) {}

    private function metadata(object $record): array
    {
        return [
            'id' => $record->id,
            'call_id' => $record->call_id,
            'label' => $record->label,
            'subject_ref' => $record->subject_ref,
            'source' => 'synthetic',
            'retain_until' => CarbonImmutable::parse($record->retain_until)->toISOString(),
        ];
    }

    public function index(RecordingRequest $request, int $organization): JsonResponse
    {
        DirectoryAccess::scope($request->user(), $organization);
        $page = DB::table('recording_metadata')
            ->where('organization_id', $organization)
            ->orderByDesc('id')
            ->paginate($request->integer('per_page', 25));
        return ApiResponse::page($request, $page, $this->metadata(...));
    }

    public function store(RecordingRequest $request, int $organization): JsonResponse
    {
        $data = $this->access->change(
            $request,
            $organization,
            'manage',
            'recordings.metadata.created',
            function () use ($request, $organization) {
                DB::table('call_records')
                    ->where('organization_id', $organization)
                    ->where('id', $request->integer('call_id'))
                    ->firstOrFail();
                $row = $request->validated() + [
                    'organization_id' => $organization,
                    'storage_ref' => 'fixture:calibration-tone',
                ];
                $id = DB::table('recording_metadata')->insertGetId($row);
                return $this->metadata((object) ($row + ['id' => $id]));
            },
        );
        return ApiResponse::success($request, $data, 201);
    }

    public function grant(RecordingRequest $r, int $organization, int $recording): JsonResponse
    {
        return ApiResponse::success($r, $this->playback->grant($r, $organization, $recording));
    }

    public function play(RecordingRequest $r, int $organization, int $recording): JsonResponse
    {
        return ApiResponse::success(
            $r,
            $this->playback->redeem($r, $organization, $recording, $r->validated('grant')),
        );
    }

    public function templates(RecordingRequest $r, int $organization): JsonResponse
    {
        DirectoryAccess::scope($r->user(), $organization);
        return ApiResponse::page(
            $r,
            DB::table('qa_templates')
                ->where('organization_id', $organization)
                ->orderBy('id')
                ->paginate($r->integer('per_page', 25)),
            fn($row) => [
                'id' => $row->id,
                'name' => $row->name,
                'criteria' => json_decode($row->criteria, true, flags: JSON_THROW_ON_ERROR),
                'weights' => $row->weights ? json_decode($row->weights, true, flags: JSON_THROW_ON_ERROR) : null,
                'critical' => json_decode($row->critical ?? '[]', true, flags: JSON_THROW_ON_ERROR),
            ],
        );
    }

    public function newTemplate(RecordingRequest $r, int $organization): JsonResponse
    {
        $data = $this->access->change(
            $r,
            $organization,
            'manage',
            'recordings.template.created',
            function () use ($r, $organization) {
                $id = DB::table('qa_templates')->insertGetId([
                    'organization_id' => $organization,
                    'name' => $r->validated('name'),
                    'criteria' => json_encode($r->validated('criteria'), JSON_THROW_ON_ERROR),
                    'weights' => $r->validated('weights') ? json_encode($r->validated('weights'), JSON_THROW_ON_ERROR) : null,
                    'critical' => $r->validated('critical') ? json_encode(array_values($r->validated('critical')), JSON_THROW_ON_ERROR) : null,
                ]);
                return ['id' => $id] + $r->validated();
            },
        );
        return ApiResponse::success($r, $data, 201);
    }

    private function answers(object $row, ?object $template = null): array
    {
        $template ??= DB::table('qa_templates')->where('id', $row->template_id)->first();
        $scores = json_decode($row->scores, true, flags: JSON_THROW_ON_ERROR);
        $result = $template === null ? [] : QaScore::evaluate(
            json_decode($template->criteria, true, flags: JSON_THROW_ON_ERROR),
            $template->weights ? json_decode($template->weights, true, flags: JSON_THROW_ON_ERROR) : null,
            $template->critical ? json_decode($template->critical, true, flags: JSON_THROW_ON_ERROR) : null,
            $scores,
        );
        return $result + [
            'id' => $row->id,
            'revision' => $row->revision,
            'template_id' => $row->template_id,
            'reviewer_id' => $row->reviewer_id,
            'recording_id' => $row->recording_id,
            'scores' => json_decode($row->scores, flags: JSON_THROW_ON_ERROR),
            'created_at' => CarbonImmutable::parse($row->created_at)->toISOString(),
        ];
    }

    public function evaluations(RecordingRequest $r, int $organization, int $recording): JsonResponse
    {
        DirectoryAccess::scope($r->user(), $organization);
        DB::table('recording_metadata')
            ->where('organization_id', $organization)
            ->where('id', $recording)
            ->firstOrFail();
        $rows = DateWindow::apply(DB::table('qa_evaluations')
            ->where('organization_id', $organization)
            ->where('recording_id', $recording), $r, 'created_at')
            ->orderByDesc('id')
            ->paginate($r->integer('per_page', 25));
        return ApiResponse::page($r, $rows, $this->answers(...));
    }

    public function assess(RecordingRequest $r, int $organization, int $recording): JsonResponse
    {
        $result = DB::transaction(function () use ($r, $organization, $recording) {
            DirectoryAccess::scope($r->user(), $organization, 'view', true);
            DB::table('recording_metadata')
                ->where('organization_id', $organization)
                ->where('id', $recording)
                ->firstOrFail();
            $template = DB::table('qa_templates')
                ->where('organization_id', $organization)
                ->where('id', $r->integer('template_id'))
                ->firstOrFail();
            $keys = json_decode($template->criteria, true, flags: JSON_THROW_ON_ERROR);
            $scores = $r->validated('scores');
            if (array_diff($keys, array_keys($scores)) || array_diff(array_keys($scores), $keys)) {
                throw ValidationException::withMessages([
                    'scores' => ['Score every criterion in the selected template.'],
                ]);
            }
            $key = [
                'organization_id' => $organization,
                'recording_id' => $recording,
                'template_id' => $template->id,
                'reviewer_id' => $r->user()->id,
            ];
            $current = (int) DB::table('qa_evaluations')->where($key)->max('revision');
            abort_if($current !== $r->integer('base_revision'), 409);
            $id = DB::table('qa_evaluations')->insertGetId(
                $key + [
                    'scores' => json_encode(array_map('intval', $scores), JSON_THROW_ON_ERROR),
                    'revision' => $current + 1,
                    'created_at' => now(),
                ],
            );
            AuditTrail::record($r, 'recordings.evaluation.revised', 'organization:' . $organization, $id);
            return $this->answers(DB::table('qa_evaluations')->where('id', $id)->firstOrFail());
        });
        return ApiResponse::success($r, $result, 201);
    }
}
