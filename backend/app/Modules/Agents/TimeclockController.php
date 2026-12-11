<?php

declare(strict_types=1);

namespace App\Modules\Agents;

use App\Modules\Foundation\Http\ApiResponse;
use App\Modules\Organizations\DirectoryAccess;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * VICIdial's timeclock. Any member clocks in and out for themselves; the three reports (User Timeclock Report, User Group Timeclock
 * Status and User Timeclock Detail) need the agents permission. Hours are the time between a clock in and the next clock out; a
 * clock in without a clock out counts until now (or the end of the report window).
 */
final class TimeclockController
{
    public static function clockedIn(int $organization, int $user): bool
    {
        return DB::table('timeclock_events')->where('organization_id', $organization)->where('user_id', $user)->orderByDesc('event_at')->orderByDesc('id')->value('event') === 'login';
    }

    public function state(Request $request, int $organization): JsonResponse
    {
        DirectoryAccess::scope($request->user(), $organization, 'useSoftphone');
        $last = DB::table('timeclock_events')->where('organization_id', $organization)->where('user_id', $request->user()->id)->orderByDesc('event_at')->orderByDesc('id')->first();
        $today = $this->seconds($organization, [$request->user()->id], CarbonImmutable::now()->startOfDay(), CarbonImmutable::now())[$request->user()->id] ?? 0;

        return ApiResponse::success($request, ['status' => $last?->event === 'login' ? 'in' : 'out',
            'since' => $last === null ? null : CarbonImmutable::parse($last->event_at)->toIso8601String(), 'seconds_today' => $today]);
    }

    public function punch(Request $request, int $organization): JsonResponse
    {
        DirectoryAccess::scope($request->user(), $organization, 'useSoftphone');
        $action = $request->validate(['action' => ['required', 'in:in,out']])['action'];
        $user = (int) $request->user()->id;
        DB::transaction(function () use ($organization, $user, $action, $request): void {
            DB::table('organization_memberships')->where('organization_id', $organization)->where('user_id', $user)->lockForUpdate()->first();
            if (self::clockedIn($organization, $user) === ($action === 'in')) {
                abort(409, $action === 'in' ? 'You are already clocked in.' : 'You are not clocked in.');
            }
            DB::table('timeclock_events')->insert(['organization_id' => $organization, 'user_id' => $user, 'event' => $action === 'in' ? 'login' : 'logout', 'event_at' => now(), 'ip_address' => $request->ip()]);
        });

        return $this->state($request, $organization);
    }

    /** view=users (hours per user), status (who is clocked in) or detail (every event of one user). */
    public function report(Request $request, int $organization): JsonResponse
    {
        DirectoryAccess::scope($request->user(), $organization);
        abort_unless($request->user()->isSuperAdmin() || $request->user()->hasPermission('agents.read', $organization), 403);
        $input = $request->validate(['view' => ['required', 'in:users,status,detail'], 'from' => ['required', 'date_format:Y-m-d'], 'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
            'team_id' => ['sometimes', 'nullable', 'integer', 'min:1'], 'user_id' => ['required_if:view,detail', 'nullable', 'integer', 'min:1'], 'timezone' => ['sometimes', 'timezone']]);
        $zone = $input['timezone'] ?? 'UTC';
        $from = CarbonImmutable::createFromFormat('!Y-m-d', $input['from'], $zone);
        $to = CarbonImmutable::createFromFormat('!Y-m-d', $input['to'], $zone)->addDay();
        if ($to > $from->addDays(31)) {
            throw ValidationException::withMessages(['to' => ['Choose up to 31 calendar days.']]);
        }
        $members = DB::table('organization_memberships as m')->join('users as u', 'u.id', '=', 'm.user_id')->leftJoin('organization_teams as t', 't.id', '=', 'm.team_id')
            ->where('m.organization_id', $organization)->when(! empty($input['team_id']), fn ($q) => $q->where('m.team_id', (int) $input['team_id']))
            ->orderBy('u.name')->get(['u.id', 'u.name', 't.name as user_group']);
        $ids = $members->pluck('id')->map(fn ($id): int => (int) $id)->all();

        if ($input['view'] === 'detail') {
            abort_unless(in_array((int) $input['user_id'], $ids, true) || ! empty($input['team_id']) === false && DB::table('organization_memberships')->where('organization_id', $organization)->where('user_id', (int) $input['user_id'])->exists(), 404);
            $events = DB::table('timeclock_events')->where('organization_id', $organization)->where('user_id', (int) $input['user_id'])->where('event_at', '>=', $from->utc())->where('event_at', '<', $to->utc())
                ->orderBy('event_at')->orderBy('id')->limit(1000)->get(['event', 'event_at', 'ip_address']);

            return ApiResponse::success($request, ['events' => $events->map(fn ($e): array => ['event' => $e->event, 'at' => CarbonImmutable::parse($e->event_at)->toIso8601String(), 'ip' => $e->ip_address])->all()]);
        }
        if ($input['view'] === 'status') {
            $rows = [];
            foreach ($members as $member) {
                $last = DB::table('timeclock_events')->where('organization_id', $organization)->where('user_id', $member->id)->orderByDesc('event_at')->orderByDesc('id')->first();
                $rows[] = ['user_id' => (int) $member->id, 'name' => $member->name, 'user_group' => $member->user_group, 'status' => $last?->event === 'login' ? 'in' : 'out',
                    'since' => $last === null ? null : CarbonImmutable::parse($last->event_at)->toIso8601String()];
            }

            return ApiResponse::success($request, ['rows' => $rows]);
        }
        $seconds = $this->seconds($organization, $ids, $from, min($to, CarbonImmutable::now()));
        $logins = DB::table('timeclock_events')->where('organization_id', $organization)->whereIn('user_id', $ids ?: [0])->where('event', 'login')
            ->where('event_at', '>=', $from->utc())->where('event_at', '<', $to->utc())->selectRaw('user_id, count(*) as n')->groupBy('user_id')->pluck('n', 'user_id');
        $rows = [];
        foreach ($members as $member) {
            if (($seconds[(int) $member->id] ?? 0) === 0 && ! isset($logins[$member->id])) {
                continue;
            }
            $rows[] = ['user_id' => (int) $member->id, 'name' => $member->name, 'user_group' => $member->user_group, 'clock_ins' => (int) ($logins[$member->id] ?? 0), 'seconds' => $seconds[(int) $member->id] ?? 0];
        }

        return ApiResponse::success($request, ['rows' => $rows, 'total_seconds' => array_sum(array_column($rows, 'seconds'))]);
    }

    /**
     * Seconds clocked in per user inside a window. An interval that started before the window counts from its start.
     *
     * @param list<int> $users
     * @return array<int, int>
     */
    private function seconds(int $organization, array $users, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $out = [];
        $open = [];
        $events = DB::table('timeclock_events')->where('organization_id', $organization)->whereIn('user_id', $users ?: [0])->where('event_at', '<', $to->utc())
            ->orderBy('event_at')->orderBy('id')->get(['user_id', 'event', 'event_at']);
        foreach ($events as $e) {
            $at = CarbonImmutable::parse($e->event_at);
            $user = (int) $e->user_id;
            if ($e->event === 'login') {
                $open[$user] ??= $at;
                continue;
            }
            if (isset($open[$user])) {
                $out[$user] = ($out[$user] ?? 0) + $this->overlap($open[$user], $at, $from, $to);
                unset($open[$user]);
            }
        }
        foreach ($open as $user => $start) {
            $out[$user] = ($out[$user] ?? 0) + $this->overlap($start, $to, $from, $to);
        }

        return $out;
    }

    private function overlap(CarbonImmutable $start, CarbonImmutable $end, CarbonImmutable $from, CarbonImmutable $to): int
    {
        $a = max($start->getTimestamp(), $from->getTimestamp());
        $b = min($end->getTimestamp(), $to->getTimestamp());

        return max(0, $b - $a);
    }
}
