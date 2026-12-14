<?php

declare(strict_types=1);

namespace App\Modules\Identity;

use App\Modules\Foundation\Http\ApiResponse;
use App\Modules\Organizations\Organization;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/** The VICIdial User Stats, User Status and Time Sheet screens for one account (calls in the workspaces you can see). */
final class UserActivityController
{
    private const SIGN_IN = 'identity.session.signed_in';
    private const SIGN_OUT = 'identity.session.signed_out';

    public function stats(Request $request, int $user): JsonResponse
    {
        [$target, $from, $to] = $this->scope($request, $user);
        $calls = $this->calls($request, $target, $from, $to);
        $statuses = (clone $calls)->selectRaw("coalesce(disposition_snapshot->>'code', disposition, outcome) as status, count(*) as calls, coalesce(sum(duration_seconds), 0) as seconds")
            ->groupBy('status')->orderByDesc('calls')->get()->map(fn ($r): array => ['status' => (string) $r->status, 'calls' => (int) $r->calls, 'seconds' => (int) $r->seconds])->all();
        $recent = (clone $calls)->orderByDesc('started_at')->limit(200)
            ->get(['started_at', 'duration_seconds', 'direction', 'number', 'outcome', 'disposition', 'disposition_snapshot'])
            ->map(fn ($r): array => ['started_at' => CarbonImmutable::parse($r->started_at)->toIso8601String(), 'seconds' => (int) $r->duration_seconds,
                'direction' => (string) $r->direction, 'number' => (string) $r->number,
                'status' => (string) ((json_decode((string) $r->disposition_snapshot, true) ?: [])['code'] ?? $r->disposition ?? $r->outcome)])->all();

        return ApiResponse::success($request, [
            'id' => $target->id, 'from' => $from->toDateString(), 'to' => $to->toDateString(),
            'total' => ['calls' => array_sum(array_column($statuses, 'calls')), 'seconds' => array_sum(array_column($statuses, 'seconds'))],
            'statuses' => $statuses, 'sessions' => $this->sessions($target, $from, $to), 'calls' => $recent,
        ]);
    }

    public function status(Request $request, int $user): JsonResponse
    {
        IdentityInput::read($request, []);
        $target = $this->visible($request, $user);
        $lastActivity = DB::table('sessions')->where('user_id', $target->id)->max('last_activity');
        $orgs = $this->organizations($request->user());
        $workspaces = DB::table('organization_memberships as m')->join('organizations as o', 'o.id', '=', 'm.organization_id')
            ->where('m.user_id', $target->id)->whereNull('o.deleted_at')->when($orgs !== null, fn ($q) => $q->whereIn('o.id', $orgs ?: [0]))
            ->orderBy('o.name')->get(['o.id', 'o.name', 'm.agent_paused', 'm.agent_pause_code', 'm.agent_call_state'])
            ->map(fn ($r): array => ['organization_id' => (int) $r->id, 'name' => (string) $r->name, 'paused' => (bool) $r->agent_paused,
                'pause_code' => $r->agent_paused ? $r->agent_pause_code : null, 'call_state' => $r->agent_call_state])->all();
        $last = fn (string $action): ?string => ($at = DB::table('identity_audit_events')->where('action', $action)->where('resource_id', (string) $target->id)->max('created_at'))
            ? CarbonImmutable::parse($at)->toIso8601String() : null;

        return ApiResponse::success($request, [
            'id' => $target->id, 'active' => (bool) $target->active,
            'signed_in' => $lastActivity !== null && (int) $lastActivity >= now()->subMinutes(5)->timestamp,
            'last_seen' => $lastActivity !== null ? CarbonImmutable::createFromTimestamp((int) $lastActivity)->toIso8601String() : null,
            'last_sign_in' => $last(self::SIGN_IN), 'last_sign_out' => $last(self::SIGN_OUT), 'workspaces' => $workspaces,
        ]);
    }

    public function timeSheet(Request $request, int $user): JsonResponse
    {
        [$target, $from, $to] = $this->scope($request, $user);
        $events = DB::table('identity_audit_events')->whereIn('action', [self::SIGN_IN, self::SIGN_OUT])->where('resource_id', (string) $target->id)
            ->whereBetween('created_at', [$from, $to])->orderBy('created_at')->get(['action', 'created_at']);
        $calls = $this->calls($request, $target, $from, $to)->selectRaw('date(started_at) as day, count(*) as calls, coalesce(sum(duration_seconds), 0) as seconds')
            ->groupBy('day')->get()->keyBy('day');
        $days = [];
        for ($day = $from; $day->lte($to); $day = $day->addDay()) {
            $key = $day->toDateString();
            $today = $events->filter(fn ($e): bool => CarbonImmutable::parse($e->created_at)->toDateString() === $key)->values();
            $logged = 0;
            $open = null;
            foreach ($today as $event) {
                $at = CarbonImmutable::parse($event->created_at);
                if ($event->action === self::SIGN_IN) {
                    $open ??= $at;
                } elseif ($open !== null) {
                    $logged += $open->diffInSeconds($at);
                    $open = null;
                }
            }
            if ($open !== null) {
                // Still signed in: count to now today, or to the end of an earlier day.
                $logged += $open->diffInSeconds(min(CarbonImmutable::now(), $day->endOfDay()));
            }
            $signIns = $today->where('action', self::SIGN_IN);
            $days[] = ['date' => $key, 'first_sign_in' => $signIns->isEmpty() ? null : CarbonImmutable::parse($signIns->first()->created_at)->toIso8601String(),
                'last_activity' => $today->isEmpty() ? null : CarbonImmutable::parse($today->last()->created_at)->toIso8601String(),
                'sign_ins' => $signIns->count(), 'logged_in_seconds' => (int) $logged,
                'calls' => (int) ($calls[$key]->calls ?? 0), 'talk_seconds' => (int) ($calls[$key]->seconds ?? 0)];
        }

        return ApiResponse::success($request, ['id' => $target->id, 'from' => $from->toDateString(), 'to' => $to->toDateString(), 'days' => $days]);
    }

    /** @return array{0: User, 1: CarbonImmutable, 2: CarbonImmutable} */
    private function scope(Request $request, int $user): array
    {
        $input = IdentityInput::read($request, ['from' => ['sometimes', 'date_format:Y-m-d'], 'to' => ['sometimes', 'date_format:Y-m-d']]);
        $target = $this->visible($request, $user);
        $from = CarbonImmutable::parse($input['from'] ?? now()->toDateString())->startOfDay();
        $to = CarbonImmutable::parse($input['to'] ?? $from->toDateString())->endOfDay();
        if ($to->lt($from) || $from->diffInDays($to) > 31) {
            throw ValidationException::withMessages(['to' => ['Choose an end date on or after the start date, at most 31 days later.']]);
        }

        return [$target, $from, $to];
    }

    private function visible(Request $request, int $user): User
    {
        Gate::authorize('viewAny', User::class);

        return User::query()->visibleInIdentityDirectory($request->user())->whereKey($user)->firstOrFail();
    }

    /** @return list<int>|null the workspaces the viewer can see (null: all, for a Super Admin) */
    private function organizations(User $actor): ?array
    {
        return $actor->isSuperAdmin() ? null : Organization::visibleTo($actor)->pluck('o.id')->map(fn ($id): int => (int) $id)->all();
    }

    private function calls(Request $request, User $target, CarbonImmutable $from, CarbonImmutable $to): \Illuminate\Database\Query\Builder
    {
        $orgs = $this->organizations($request->user());

        return DB::table('softphone_calls')->where('user_id', $target->id)->whereBetween('started_at', [$from, $to])
            ->when($orgs !== null, fn ($q) => $q->whereIn('organization_id', $orgs ?: [0]));
    }

    private function sessions(User $target, CarbonImmutable $from, CarbonImmutable $to): array
    {
        return DB::table('identity_audit_events')->whereIn('action', [self::SIGN_IN, self::SIGN_OUT])->where('resource_id', (string) $target->id)
            ->whereBetween('created_at', [$from, $to])->orderBy('created_at')->limit(500)->get(['action', 'created_at'])
            ->map(fn ($e): array => ['event' => $e->action === self::SIGN_IN ? 'LOGIN' : 'LOGOUT', 'at' => CarbonImmutable::parse($e->created_at)->toIso8601String()])->all();
    }
}
