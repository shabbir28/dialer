<?php

declare(strict_types=1);

namespace App\Modules\Reports;

use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class OperationalReport
{
    public const PERMISSIONS = [
        'disposition-summary' => 'callbacks.read', 'disposition-report' => 'callbacks.read', 'callbacks' => 'callbacks.read',
        'inbound-sla' => 'inbound.read', 'inbound-calls' => 'inbound.read', 'call-history' => 'calls.read',
        'recordings' => 'recordings.read', 'admin-activity' => 'identity.audit.read', 'billing-usage' => 'billing.read',
        'agent-calls' => 'agents.read', 'calls-by-day' => 'agents.read', 'calls-by-hour' => 'agents.read',
        'agent-dispositions' => 'agents.read', 'system-summary' => 'monitoring.read', 'server-health' => 'monitoring.read',
        'timeclock' => 'agents.read', 'timeclock-detail' => 'agents.read', 'timeclock-status' => 'agents.read', 'group-hourly' => 'agents.read',
        'transfers' => 'agents.read', 'call-control-audit' => 'calls.read', 'schedule-adherence' => 'agents.read',
    ];

    public const FILTERS = [
        'disposition-summary' => ['category'], 'disposition-report' => ['category', 'search'], 'callbacks' => ['state', 'search'],
        'inbound-sla' => ['queue', 'target'], 'inbound-calls' => ['queue', 'state', 'search'],
        'call-history' => ['state', 'direction', 'search'], 'recordings' => ['direction', 'search'],
        'admin-activity' => ['search'], 'billing-usage' => ['group', 'currency'],
        'agent-calls' => ['direction', 'search'], 'calls-by-day' => ['direction'], 'calls-by-hour' => ['direction'],
        'agent-dispositions' => ['search'], 'system-summary' => [], 'server-health' => [],
        'timeclock' => ['search'], 'timeclock-detail' => ['search'], 'timeclock-status' => ['search'], 'group-hourly' => ['direction'],
        'transfers' => ['direction', 'search'], 'call-control-audit' => ['search'], 'schedule-adherence' => ['search'],
    ];

    public function read(int $organization, array $input): array
    {
        $start = CarbonImmutable::createFromFormat('!Y-m-d', $input['from'], $input['timezone']);
        $end = CarbonImmutable::createFromFormat('!Y-m-d', $input['to'], $input['timezone'])->addDay();
        if ($end > $start->addDays(31)) {
            throw ValidationException::withMessages(['to' => ['Choose up to 31 calendar days.']]);
        }

        $window = [$start->utc()->toIso8601String(), $end->utc()->toIso8601String()];
        $filter = $input['filter'] ?? [];
        $report = $input['report'];
        [$query, $columns, $metrics, $options] = match ($report) {
            'inbound-sla', 'inbound-calls', 'call-history' => $this->calls($organization, $report, $window, $filter),
            'disposition-summary', 'disposition-report' => $this->dispositions($organization, $report, $window, $filter),
            'callbacks' => $this->callbacks($organization, $window, $filter),
            'recordings' => $this->recordings($organization, $window, $filter),
            'admin-activity' => $this->audit($organization, $window, $filter),
            'billing-usage' => $this->billing($organization, $window, $filter, $input['timezone']),
            'agent-calls' => $this->agentCalls($organization, $window, $filter),
            'calls-by-day', 'calls-by-hour' => $this->callBuckets($organization, $report, $window, $filter, $input['timezone']),
            'agent-dispositions' => $this->agentDispositions($organization, $window, $filter),
            'system-summary' => $this->systemSummary($organization, $input['timezone']),
            'server-health' => $this->serverHealth($organization),
            'timeclock', 'timeclock-detail' => $this->timeClock($organization, $report, $window, $filter, $input['timezone']),
            'timeclock-status' => $this->timeClockStatus($organization, $filter),
            'group-hourly' => $this->groupHourly($organization, $window, $filter, $input['timezone']),
            'transfers' => $this->transfers($organization, $window, $filter),
            'call-control-audit' => $this->controlAudit($organization, $window, $filter),
            'schedule-adherence' => $this->scheduleAdherence($organization, $input['from'], $input['to'], $filter, $input['timezone']),
        };
        $page = $query->paginate($input['per_page'] ?? 25, ['*'], 'page', $input['page'] ?? 1);

        return [
            'source' => 'workspace', 'columns' => array_values($columns),
            'rows' => $page->getCollection()->map(fn ($row): array => array_map(
                // PDO returns float8 as text before PHP 8.4; keep percentages numeric on every supported runtime.
                static fn (string $field) => str_ends_with($field, '_percent') && $row->$field !== null
                    ? (float) $row->$field : $row->$field,
                array_keys($columns),
            ))->all(),
            'metrics' => $metrics, 'options' => $options,
            'page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(),
        ];
    }

    private function calls(int $org, string $report, array $window, array $filter): array
    {
        $calls = DB::table('call_records as c')->where('c.organization_id', $org);
        $history = $report === 'call-history';
        if (!$history) {
            $calls->where('c.direction', 'inbound');
        }
        $this->period($calls, DB::raw('COALESCE(c.started_at, c.last_event_at)'), $window);
        $options = $history ? [] : (clone $calls)->whereNotNull('c.queue_code')->distinct()->orderBy('c.queue_code')
            ->get(['c.queue_code as value', 'c.queue_code as label'])->all();
        $calls->when(isset($filter['queue']), fn (Builder $q) => $q->where('c.queue_code', $filter['queue']))
            ->when(isset($filter['direction']), fn (Builder $q) => $q->where('c.direction', $filter['direction']))
            ->when(isset($filter['state']), fn (Builder $q) => $q->where('c.state', $filter['state']));
        $this->search($calls, $filter, ['c.correlation_id', 'c.queue_code', 'c.id']);

        $firstAnswer = DB::table('call_legs as l')->whereColumn('l.call_id', 'c.id')
            ->whereIn('l.state', ['active', 'completed'])->whereColumn('l.answered_at', '>=', 'c.started_at')
            ->selectRaw('MIN(l.answered_at) AS at');
        $calls->leftJoinLateral($firstAnswer, 'answer');
        $knownAnswer = 'NOT c.has_gaps AND answer.at IS NOT NULL';
        $wait = 'EXTRACT(EPOCH FROM answer.at - c.started_at)';
        if ($report === 'inbound-sla') {
            $target = $filter['target'] ?? 20;
            $calls->whereNotNull('c.queue_code')->whereNotNull('c.started_at');
            $counts = (clone $calls)->selectRaw("COUNT(*) AS offered, COUNT(*) FILTER (WHERE $knownAnswer) AS answered,
                COUNT(*) FILTER (WHERE $knownAnswer AND $wait <= ?) AS within_target", [$target])->first();
            $metrics = [
                $this->metric('Offered', $counts->offered),
                $this->metric('Answered', $counts->answered),
                $this->metric('Within target', $counts->within_target),
                $this->metric('SLA '.$target.'s', $this->percentage((int) $counts->within_target, (int) $counts->offered)),
            ];
            $query = $calls->groupBy('c.queue_code')->orderBy('c.queue_code')
                ->selectRaw("c.queue_code, COUNT(*)::integer AS offered,
                    COUNT(*) FILTER (WHERE $knownAnswer)::integer AS answered,
                    COUNT(*) FILTER (WHERE NOT c.has_gaps AND c.state = 'completed' AND answer.at IS NULL)::integer AS ended_unanswered,
                    ROUND(100.0 * COUNT(*) FILTER (WHERE $knownAnswer AND $wait <= ?) / COUNT(*), 1)::float8 AS sla_percent", [$target]);
            return [$query, [
                'queue_code' => 'Queue', 'offered' => 'Offered', 'answered' => 'Answered',
                'ended_unanswered' => 'Ended without answer', 'sla_percent' => 'Observed SLA %',
            ], $metrics, $options];
        }

        $counts = (clone $calls)->selectRaw("COUNT(*) AS calls, COUNT(*) FILTER (WHERE $knownAnswer) AS answered,
            COUNT(*) FILTER (WHERE c.has_gaps) AS incomplete")->first();
        $metrics = [$this->metric('Calls', $counts->calls), $this->metric('Answered', $counts->answered),
            $this->metric('Incomplete', $counts->incomplete)];
        $query = $calls->orderByRaw('COALESCE(c.started_at, c.last_event_at) DESC')->orderByDesc('c.id')
            ->select('c.id', 'c.correlation_id', 'c.direction', 'c.queue_code', 'c.state', 'c.started_at', 'c.last_event_at', 'c.leg_count')
            ->selectRaw("CASE WHEN $knownAnswer THEN FLOOR($wait)::integer END AS wait_seconds,
                CASE WHEN NOT c.has_gaps AND c.ended_at >= c.started_at THEN FLOOR(EXTRACT(EPOCH FROM c.ended_at - c.started_at))::integer END AS duration_seconds");
        $columns = ['id' => 'Call ID', 'correlation_id' => 'Reference', 'started_at' => 'Started at',
            ...($history ? ['direction' => 'Direction'] : []), 'queue_code' => 'Queue', 'state' => 'State',
            'wait_seconds' => 'Time to answer (s)', 'duration_seconds' => 'Observed duration (s)', 'leg_count' => 'Legs',
            'last_event_at' => 'Last observation'];
        return [$query, $columns, $metrics, $options];
    }

    private function dispositions(int $org, string $report, array $window, array $filter): array
    {
        $base = DB::table('call_dispositions as d')->join('disposition_categories as c', fn ($j) =>
            $j->on('c.id', '=', 'd.category_id')->on('c.organization_id', '=', 'd.organization_id'))
            ->where('d.organization_id', $org);
        $this->period($base, 'd.recorded_at', $window);
        $options = (clone $base)->distinct()->orderBy('c.name')->get(['c.id as value', 'c.name as label'])->all();
        $base->when(isset($filter['category']), fn (Builder $q) => $q->where('d.category_id', $filter['category']));
        $this->search($base, $filter, ['c.name', 'd.call_id']);
        $totals = (clone $base)->selectRaw('COUNT(*) AS records, COUNT(DISTINCT d.category_id) AS categories')->first();
        $metrics = [$this->metric('Dispositions', $totals->records), $this->metric('Distinct codes', $totals->categories)];
        if ($report === 'disposition-summary') {
            $query = $base->groupBy('c.id', 'c.name', 'c.effect')->orderByDesc('records')->orderBy('c.name')
                ->selectRaw('c.name, c.effect, COUNT(*)::integer AS records,
                    ROUND(100.0 * COUNT(*) / SUM(COUNT(*)) OVER (), 1)::float8 AS share_percent');
            return [$query, ['name' => 'Disposition', 'effect' => 'Effect', 'records' => 'Count', 'share_percent' => 'Share %'],
                $metrics, $options];
        }
        $query = $base->orderByDesc('d.recorded_at')->orderByDesc('d.id')
            ->select('d.id', 'd.call_id', 'c.name', 'c.effect', 'd.recorded_at');
        return [$query, ['call_id' => 'Call ID', 'name' => 'Disposition', 'effect' => 'Effect', 'recorded_at' => 'Recorded at'],
            $metrics, $options];
    }

    private function callbacks(int $org, array $window, array $filter): array
    {
        $query = DB::table('requested_callbacks')->where('organization_id', $org);
        $this->period($query, 'requested_at', $window);
        $query->when(($filter['state'] ?? null) === 'pending', fn (Builder $q) => $q->whereNull('cancelled_at'))
            ->when(($filter['state'] ?? null) === 'cancelled', fn (Builder $q) => $q->whereNotNull('cancelled_at'));
        $this->search($query, $filter, ['id']);
        $counts = (clone $query)->selectRaw('COUNT(*) AS total, COUNT(cancelled_at) AS cancelled')->first();
        $metrics = [$this->metric('Scheduled records', $counts->total),
            $this->metric('Pending', (int) $counts->total - (int) $counts->cancelled), $this->metric('Cancelled', $counts->cancelled)];
        return [$query->orderByDesc('requested_at')->orderByDesc('id')->select('id', 'requested_at', 'timezone', 'cancelled_at')
            ->selectRaw("CASE WHEN cancelled_at IS NULL THEN 'Pending' ELSE 'Cancelled' END AS state"),
            ['id' => 'Callback ID', 'requested_at' => 'Requested time', 'timezone' => 'Timezone', 'state' => 'Status',
                'cancelled_at' => 'Cancelled at'], $metrics, []];
    }

    private function recordings(int $org, array $window, array $filter): array
    {
        $query = DB::table('recording_metadata as r')->join('call_records as c', fn ($j) =>
            $j->on('c.id', '=', 'r.call_id')->on('c.organization_id', '=', 'r.organization_id'))
            ->where('r.organization_id', $org)->where('r.retain_until', '>', now());
        $this->period($query, DB::raw('COALESCE(c.started_at, c.last_event_at)'), $window);
        $query->when(isset($filter['direction']), fn (Builder $q) => $q->where('c.direction', $filter['direction']));
        $this->search($query, $filter, ['r.label', 'r.call_id']);
        $count = $query->count();
        return [$query->orderByRaw('COALESCE(c.started_at, c.last_event_at) DESC')->orderByDesc('r.id')
            ->select('r.id', 'r.label', 'r.call_id', 'c.direction', 'r.retain_until')
            ->selectRaw('COALESCE(c.started_at, c.last_event_at) AS call_time'),
            ['id' => 'Recording ID', 'label' => 'Label', 'call_id' => 'Call ID', 'direction' => 'Direction', 'call_time' => 'Observed call time',
                'retain_until' => 'Retained until'], [$this->metric('Retained recordings', $count)], []];
    }

    private function audit(int $org, array $window, array $filter): array
    {
        $query = DB::table('identity_audit_events')->where('scope', 'organization:'.$org);
        $this->period($query, 'created_at', $window);
        $this->search($query, $filter, ['action', 'actor_id']);
        $count = $query->count();
        return [$query->orderByDesc('created_at')->orderByDesc('id')->select('created_at', 'actor_id', 'action', 'resource_id', 'request_id'),
            ['created_at' => 'When', 'actor_id' => 'Actor ID', 'action' => 'Action', 'resource_id' => 'Resource ID',
                'request_id' => 'Request ID'], [$this->metric('Organization events', $count)], []];
    }

    private function billing(int $org, array $window, array $filter, string $timezone): array
    {
        $query = DB::table('billing_reconciliations as b')->join('carrier_assets as t', fn ($j) =>
            $j->on('t.id', '=', 'b.carrier_id')->on('t.organization_id', '=', 'b.organization_id'))
            ->join('call_records as c', fn ($j) => $j->on('c.id', '=', 'b.call_id')->on('c.organization_id', '=', 'b.organization_id'))
            ->where('b.organization_id', $org);
        $this->period($query, 'b.created_at', $window);
        $options = (clone $query)->distinct()->orderBy('b.currency')->get(['b.currency as value', 'b.currency as label'])->all();
        $query->when(isset($filter['currency']), fn (Builder $q) => $q->where('b.currency', $filter['currency']));
        $counts = (clone $query)->selectRaw('COUNT(*) AS records, COUNT(DISTINCT b.call_id) AS calls, COALESCE(SUM(b.reported_seconds), 0) AS seconds')->first();
        $metrics = [$this->metric('Usage records', $counts->records), $this->metric('Calls', $counts->calls),
            $this->metric('Reported seconds', $counts->seconds)];
        $group = $filter['group'] ?? 'day';
        match ($group) {
            'carrier' => $query->selectRaw("t.name || ' (' || t.code || ')' AS bucket"),
            'direction' => $query->selectRaw('c.direction AS bucket'),
            default => $query->selectRaw('(b.created_at AT TIME ZONE ?)::date AS bucket', [$timezone]),
        };
        $query->groupBy('bucket', 'b.currency')->orderBy('bucket')->orderBy('b.currency')
            ->selectRaw('b.currency, COUNT(*)::integer AS records, SUM(b.reported_seconds)::bigint AS seconds,
                SUM(b.reported_minor)::bigint AS reported_minor, SUM(b.expected_minor)::bigint AS expected_minor');
        return [$query, ['bucket' => ucfirst($group), 'currency' => 'Currency', 'records' => 'Usage records', 'seconds' => 'Reported seconds',
            'reported_minor' => 'Reported cost (minor units)', 'expected_minor' => 'Calculated cost (minor units)'], $metrics, $options];
    }

    /** Softphone calls grouped by agent. A call counts as connected only when its recorded outcome is "completed". */
    private function agentCalls(int $org, array $window, array $filter): array
    {
        $calls = $this->softphone($org, $window, $filter)->join('users as u', 'u.id', '=', 's.user_id');
        $this->search($calls, $filter, ['u.name']);
        $t = (clone $calls)->selectRaw("COUNT(*) AS calls, COUNT(*) FILTER (WHERE s.outcome = 'completed') AS connected,
            COALESCE(SUM(s.duration_seconds) FILTER (WHERE s.outcome = 'completed'), 0) AS talk")->first();
        $metrics = [$this->metric('Calls', $t->calls), $this->metric('Connected', $t->connected),
            $this->metric('Talk seconds', $t->talk), $this->metric('Contact rate', $this->percentage((int) $t->connected, (int) $t->calls))];
        $query = $calls->groupBy('u.id', 'u.name')->orderByDesc(DB::raw('COUNT(*)'))->orderBy('u.name')->selectRaw($this->bucketMetrics('u.id AS user_id, u.name AS agent'));
        return [$query, $this->bucketColumns(['user_id' => 'Agent ID', 'agent' => 'Agent']), $metrics, []];
    }

    /** Softphone calls grouped by calendar day or by hour of day in the report time zone. */
    private function callBuckets(int $org, string $report, array $window, array $filter, string $timezone): array
    {
        $daily = $report === 'calls-by-day';
        $calls = $this->softphone($org, $window, $filter);
        $local = $daily ? '(s.started_at AT TIME ZONE ?)::date' : 'EXTRACT(HOUR FROM s.started_at AT TIME ZONE ?)::integer';
        $t = (clone $calls)->selectRaw("COUNT(*) AS calls, COUNT(*) FILTER (WHERE s.outcome = 'completed') AS connected")->first();
        $metrics = [$this->metric('Calls', $t->calls), $this->metric('Connected', $t->connected),
            $this->metric('Contact rate', $this->percentage((int) $t->connected, (int) $t->calls))];
        $query = $calls->groupBy('bucket')->orderBy('bucket')
            ->selectRaw($this->bucketMetrics($local.' AS bucket'), [$timezone]);
        return [$query, $this->bucketColumns(['bucket' => $daily ? 'Day' : 'Hour (0-23)']), $metrics, []];
    }

    /** Clocked time per member per local day (`timeclock`) or every clock-in and clock-out (`timeclock-detail`). */
    private function timeClock(int $org, string $report, array $window, array $filter, string $timezone): array
    {
        $entries = DB::table('time_clock_entries as t')->join('users as u', 'u.id', '=', 't.user_id')->where('t.organization_id', $org);
        $this->period($entries, 't.clocked_in_at', $window);
        $this->search($entries, $filter, ['u.name']);
        $seconds = 'EXTRACT(EPOCH FROM (COALESCE(t.clocked_out_at, now()) - t.clocked_in_at))';
        $total = (clone $entries)->selectRaw("COUNT(*) AS sessions, COALESCE(SUM($seconds), 0)::bigint AS seconds, COUNT(*) FILTER (WHERE t.clocked_out_at IS NULL) AS open")->first();
        $metrics = [$this->metric('Sessions', $total->sessions), $this->metric('Clocked seconds', $total->seconds), $this->metric('Still clocked in', $total->open)];
        if ($report === 'timeclock-detail') {
            $query = $entries->orderByDesc('t.clocked_in_at')->orderByDesc('t.id')->selectRaw(
                "t.id AS entry_id, u.name AS agent, to_char(t.clocked_in_at AT TIME ZONE ?, 'YYYY-MM-DD HH24:MI') AS clock_in,
                 COALESCE(to_char(t.clocked_out_at AT TIME ZONE ?, 'YYYY-MM-DD HH24:MI'), '(still in)') AS clock_out,
                 $seconds::bigint AS clocked_seconds", [$timezone, $timezone]);

            return [$query, ['entry_id' => 'Entry', 'agent' => 'Agent', 'clock_in' => 'Clock in', 'clock_out' => 'Clock out', 'clocked_seconds' => 'Seconds'], $metrics, []];
        }
        $query = $entries->groupBy('u.id', 'u.name', 'bucket')->orderBy('bucket', 'desc')->orderBy('u.name')->selectRaw(
            "u.id AS user_id, u.name AS agent, (t.clocked_in_at AT TIME ZONE ?)::date AS bucket, COUNT(*)::integer AS sessions,
             to_char(MIN(t.clocked_in_at AT TIME ZONE ?), 'HH24:MI') AS first_in,
             CASE WHEN COUNT(*) FILTER (WHERE t.clocked_out_at IS NULL) > 0 THEN '(still in)'
                  ELSE to_char(MAX(t.clocked_out_at AT TIME ZONE ?), 'HH24:MI') END AS last_out,
             COALESCE(SUM($seconds), 0)::bigint AS clocked_seconds", [$timezone, $timezone, $timezone]);

        return [$query, ['user_id' => 'Agent ID', 'agent' => 'Agent', 'bucket' => 'Day', 'sessions' => 'Sessions', 'first_in' => 'First in', 'last_out' => 'Last out', 'clocked_seconds' => 'Clocked seconds'], $metrics, []];
    }

    /** Who is clocked in right now, with their user group. The date range does not apply. */
    private function timeClockStatus(int $org, array $filter): array
    {
        $open = DB::table('time_clock_entries as t')->join('users as u', 'u.id', '=', 't.user_id')
            ->leftJoin('organization_memberships as m', fn ($j) => $j->on('m.user_id', '=', 't.user_id')->on('m.organization_id', '=', 't.organization_id'))
            ->leftJoin('organization_teams as g', fn ($j) => $j->on('g.id', '=', 'm.team_id')->on('g.organization_id', '=', 'm.organization_id'))
            ->where('t.organization_id', $org)->whereNull('t.clocked_out_at');
        $this->search($open, $filter, ['u.name', 'g.name']);
        $count = (clone $open)->count();
        $query = $open->orderBy('t.clocked_in_at')->orderBy('t.id')->selectRaw(
            "u.id AS user_id, u.name AS agent, COALESCE(g.name, '(no group)') AS user_group, t.clocked_in_at AS since,
             FLOOR(EXTRACT(EPOCH FROM (now() - t.clocked_in_at)) / 60)::bigint AS minutes_in");

        return [$query, ['user_id' => 'Agent ID', 'agent' => 'Agent', 'user_group' => 'User group', 'since' => 'Clocked in at', 'minutes_in' => 'Minutes in'],
            [$this->metric('Clocked in now', $count)], []];
    }

    /** Softphone calls per user group and hour of day in the report time zone. */
    private function groupHourly(int $org, array $window, array $filter, string $timezone): array
    {
        $calls = $this->softphone($org, $window, $filter)
            ->leftJoin('organization_memberships as m', fn ($j) => $j->on('m.user_id', '=', 's.user_id')->on('m.organization_id', '=', 's.organization_id'))
            ->leftJoin('organization_teams as g', fn ($j) => $j->on('g.id', '=', 'm.team_id')->on('g.organization_id', '=', 'm.organization_id'));
        $t = (clone $calls)->selectRaw("COUNT(*) AS calls, COUNT(*) FILTER (WHERE s.outcome = 'completed') AS connected")->first();
        $metrics = [$this->metric('Calls', $t->calls), $this->metric('Connected', $t->connected),
            $this->metric('Contact rate', $this->percentage((int) $t->connected, (int) $t->calls))];
        $query = $calls->groupByRaw("COALESCE(g.name, '(no group)')")->groupBy('bucket')->orderByRaw("COALESCE(g.name, '(no group)')")->orderBy('bucket')
            ->selectRaw($this->bucketMetrics("COALESCE(g.name, '(no group)') AS user_group, EXTRACT(HOUR FROM s.started_at AT TIME ZONE ?)::integer AS bucket"), [$timezone]);

        return [$query, $this->bucketColumns(['user_group' => 'User group', 'bucket' => 'Hour (0-23)']), $metrics, []];
    }

    private function agentDispositions(int $org, array $window, array $filter): array
    {
        $calls = DB::table('softphone_calls as s')->where('s.organization_id', $org);
        $this->period($calls, 's.started_at', $window);
        $this->search($calls, $filter, ["COALESCE(s.disposition, '')"]);
        $total = (clone $calls)->count();
        $query = $calls->groupByRaw("COALESCE(s.disposition, '(none)')")->orderByDesc(DB::raw('COUNT(*)'))->orderByRaw("COALESCE(s.disposition, '(none)')")
            ->selectRaw("COALESCE(s.disposition, '(none)') AS disposition, COUNT(*)::integer AS calls,
                ROUND(100.0 * COUNT(*) / SUM(COUNT(*)) OVER (), 1)::float8 AS share_percent");
        return [$query, ['disposition' => 'Disposition', 'calls' => 'Calls', 'share_percent' => 'Share %'],
            [$this->metric('Calls', $total)], []];
    }

    private function softphone(int $org, array $window, array $filter): Builder
    {
        $calls = DB::table('softphone_calls as s')->where('s.organization_id', $org);
        $this->period($calls, 's.started_at', $window);
        return $calls->when(isset($filter['direction']), fn (Builder $q) => $q->where('s.direction', $filter['direction']));
    }

    private function bucketMetrics(string $lead): string
    {
        return $lead.", COUNT(*)::integer AS calls,
            COUNT(*) FILTER (WHERE s.direction = 'inbound')::integer AS inbound,
            COUNT(*) FILTER (WHERE s.direction = 'outbound')::integer AS outbound,
            COUNT(*) FILTER (WHERE s.outcome = 'completed')::integer AS connected,
            COUNT(*) FILTER (WHERE s.outcome <> 'completed')::integer AS not_connected,
            COALESCE(SUM(s.duration_seconds) FILTER (WHERE s.outcome = 'completed'), 0)::bigint AS talk_seconds,
            COALESCE(ROUND(AVG(s.duration_seconds) FILTER (WHERE s.outcome = 'completed')), 0)::integer AS avg_talk_seconds,
            ROUND(100.0 * COUNT(*) FILTER (WHERE s.outcome = 'completed') / COUNT(*), 1)::float8 AS contact_percent";
    }

    private function bucketColumns(array $lead): array
    {
        return $lead + ['calls' => 'Calls', 'inbound' => 'Inbound', 'outbound' => 'Outbound', 'connected' => 'Connected',
            'not_connected' => 'Not connected', 'talk_seconds' => 'Talk seconds', 'avg_talk_seconds' => 'Avg talk (s)', 'contact_percent' => 'Contact %'];
    }

    /** Counts read live from this workspace's own tables. Provider-side counts are only included when observed. */
    private function systemSummary(int $org, string $timezone): array
    {
        $today = CarbonImmutable::now($timezone)->startOfDay();
        $edges = [$today->utc(), $today->addDay()->utc(), $today->subDay()->utc()];
        $loggedIn = time() - 600;
        $items = [
            ['Users with a session in the last 10 minutes', "(SELECT COUNT(DISTINCT s.user_id) FROM sessions s JOIN organization_memberships m ON m.user_id = s.user_id WHERE m.organization_id = ? AND s.last_activity > ?)", [$org, $loggedIn]],
            ['Agents observed ready', "(SELECT COUNT(*) FROM agent_registrations WHERE organization_id = ? AND deleted_at IS NULL AND state = 'available')", [$org]],
            ['Agents observed paused', "(SELECT COUNT(*) FROM agent_registrations WHERE organization_id = ? AND deleted_at IS NULL AND state = 'paused')", [$org]],
            ['Agents observed on a call', "(SELECT COUNT(*) FROM agent_registrations WHERE organization_id = ? AND deleted_at IS NULL AND state = 'connected')", [$org]],
            ['Agents observed in wrap-up', "(SELECT COUNT(*) FROM agent_registrations WHERE organization_id = ? AND deleted_at IS NULL AND state = 'wrap_up')", [$org]],
            ['Active calls (observed)', "(SELECT COUNT(*) FROM call_records WHERE organization_id = ? AND state = 'active')", [$org]],
            ['Campaigns', "(SELECT COUNT(*) FROM campaigns WHERE organization_id = ? AND archived_at IS NULL)", [$org]],
            ['Archived campaigns', "(SELECT COUNT(*) FROM campaigns WHERE organization_id = ? AND archived_at IS NOT NULL)", [$org]],
            ['Active users', "(SELECT COUNT(*) FROM organization_memberships m JOIN users u ON u.id = m.user_id WHERE m.organization_id = ? AND u.active AND u.deleted_at IS NULL)", [$org]],
            ['Inactive users', "(SELECT COUNT(*) FROM organization_memberships m JOIN users u ON u.id = m.user_id WHERE m.organization_id = ? AND NOT u.active AND u.deleted_at IS NULL)", [$org]],
            ['Lead lists', "(SELECT COUNT(*) FROM lead_lists WHERE organization_id = ? AND deleted_at IS NULL)", [$org]],
            ['Inbound destinations (numbers, queues)', "(SELECT COUNT(*) FROM inbound_destinations WHERE organization_id = ?)", [$org]],
            ['Observed calls today', "(SELECT COUNT(*) FROM call_records WHERE organization_id = ? AND COALESCE(started_at, last_event_at) >= ? AND COALESCE(started_at, last_event_at) < ?)", [$org, $edges[0], $edges[1]]],
            ['Observed calls yesterday', "(SELECT COUNT(*) FROM call_records WHERE organization_id = ? AND COALESCE(started_at, last_event_at) >= ? AND COALESCE(started_at, last_event_at) < ?)", [$org, $edges[2], $edges[0]]],
            ['Softphone calls today', "(SELECT COUNT(*) FROM softphone_calls WHERE organization_id = ? AND started_at >= ? AND started_at < ?)", [$org, $edges[0], $edges[1]]],
            ['Softphone calls yesterday', "(SELECT COUNT(*) FROM softphone_calls WHERE organization_id = ? AND started_at >= ? AND started_at < ?)", [$org, $edges[2], $edges[0]]],
        ];
        return [$this->listing($items), ['item' => 'Measure', 'value' => 'Value'],
            [$this->metric('Measures', count($items))], []];
    }

    /** Only what this application can measure itself; host CPU, memory and disk are not collected. */
    private function serverHealth(int $org): array
    {
        $items = [
            ['Database connection', "(SELECT 'Connected')", []],
            ['Telephony provider mode', "(SELECT ?::text)", [(string) config('dialer.provider')]],
            ['Pending queue jobs', \Illuminate\Support\Facades\Schema::hasTable('jobs') ? '(SELECT COUNT(*) FROM jobs)' : "(SELECT 'Not collected')", []],
            ['Failed queue jobs', "(SELECT COUNT(*) FROM failed_jobs)", []],
            ['Last agent observation', "(SELECT MAX(observed_at)::text FROM agent_registrations WHERE organization_id = ?)", [$org]],
            ['Last call event', "(SELECT MAX(last_event_at)::text FROM call_records WHERE organization_id = ?)", [$org]],
            ['Active sessions in the last 10 minutes', "(SELECT COUNT(*) FROM sessions WHERE last_activity > ?)", [time() - 600]],
            ['CPU, memory, disk and load', "(SELECT 'Not collected')", []],
            ['Redis connectivity', "(SELECT 'Not collected')", []],
            ['Telephony server channels', "(SELECT 'Not collected')", []],
        ];
        return [$this->listing($items), ['item' => 'Measure', 'value' => 'Value'], [$this->metric('Measures', count($items))], []];
    }

    /** @param list<array{0:string,1:string,2:array}> $items */
    private function listing(array $items): Builder
    {
        $sql = implode(' UNION ALL ', array_map(fn (array $i): string => 'SELECT ?::text AS item, '.$i[1].'::text AS value, ?::integer AS position', $items));
        $bindings = [];
        foreach ($items as $position => $i) {
            $bindings = [...$bindings, $i[0], ...$i[2], $position];
        }
        return DB::query()->fromRaw("($sql) AS measures", $bindings)->orderBy('position')->select('item', 'value');
    }

    /** Softphone calls that were transferred, per agent. */
    private function transfers(int $org, array $window, array $filter): array
    {
        $calls = $this->softphone($org, $window, $filter)->join('users as u', 'u.id', '=', 's.user_id')->whereNotNull('s.transferred_to');
        $this->search($calls, $filter, ['u.name']);
        $t = (clone $calls)->selectRaw("COUNT(*) AS transfers, COUNT(*) FILTER (WHERE s.outcome = 'completed') AS connected")->first();
        $metrics = [$this->metric('Transfers', $t->transfers), $this->metric('Connected', $t->connected),
            $this->metric('Connect rate', $this->percentage((int) $t->connected, (int) $t->transfers))];
        $query = $calls->groupBy('u.id', 'u.name')->orderByDesc(DB::raw('COUNT(*)'))->orderBy('u.name')->selectRaw(
            "u.id AS user_id, u.name AS agent, COUNT(*)::integer AS transfers,
             COUNT(*) FILTER (WHERE s.outcome = 'completed')::integer AS connected,
             ROUND(100.0 * COUNT(*) FILTER (WHERE s.outcome = 'completed') / COUNT(*), 1)::float8 AS connected_percent,
             COALESCE(SUM(s.duration_seconds) FILTER (WHERE s.outcome = 'completed'), 0)::bigint AS talk_seconds");

        return [$query, ['user_id' => 'Agent ID', 'agent' => 'Agent', 'transfers' => 'Transfers', 'connected' => 'Connected',
            'connected_percent' => 'Connected %', 'talk_seconds' => 'Talk seconds'], $metrics, []];
    }

    /** Every call-control request with the client that made it. Request parameters are never shown. */
    private function controlAudit(int $org, array $window, array $filter): array
    {
        $actions = DB::table('call_control_actions as a')->leftJoin('personal_access_tokens as p', fn ($j) =>
            $j->on('p.id', '=', 'a.key_id')->on('p.organization_id', '=', 'a.organization_id'))->where('a.organization_id', $org);
        $this->period($actions, 'a.created_at', $window);
        $this->search($actions, $filter, ['a.operation', 'a.call_id', 'p.name']);
        $count = (clone $actions)->count();
        $simulated = (clone $actions)->where('a.mode', 'simulation')->count();
        $query = $actions->orderByDesc('a.created_at')->orderByDesc('a.id')->selectRaw(
            "a.id, a.created_at, a.operation, a.mode, a.call_id, COALESCE(p.name, '(signed-in user)') AS client");

        return [$query, ['id' => 'Request ID', 'created_at' => 'Requested at', 'operation' => 'Operation', 'mode' => 'Mode',
            'call_id' => 'Call ID', 'client' => 'Originating client'],
            [$this->metric('Requests', $count), $this->metric('Simulated', $simulated)], []];
    }

    /** Scheduled shift minutes against clocked minutes per agent and day, for days that have already started. */
    private function scheduleAdherence(int $org, string $from, string $to, array $filter, string $timezone): array
    {
        $plan = <<<'SQL'
            (SELECT u.id AS user_id, u.name AS agent, d::date AS day, s.name AS shift,
                ROUND(EXTRACT(EPOCH FROM (CASE WHEN s.ends::time > s.starts::time THEN s.ends::time - s.starts::time
                    ELSE s.ends::time - s.starts::time + interval '24 hours' END)) / 60)::integer AS scheduled_minutes,
                COALESCE((SELECT ROUND(SUM(EXTRACT(EPOCH FROM (COALESCE(t.clocked_out_at, now()) - t.clocked_in_at))) / 60)
                    FROM time_clock_entries t WHERE t.organization_id = s.organization_id AND t.user_id = u.id
                    AND (t.clocked_in_at AT TIME ZONE ?)::date = d::date), 0)::integer AS clocked_minutes
            FROM shifts s
            JOIN organization_memberships m ON m.organization_id = s.organization_id AND m.team_id IS NOT NULL
                AND s.team_ids @> to_jsonb(m.team_id)
            JOIN users u ON u.id = m.user_id AND u.deleted_at IS NULL
            CROSS JOIN generate_series(CAST(? AS date), CAST(? AS date), interval '1 day') AS d
            WHERE s.organization_id = ? AND s.archived_at IS NULL
                AND s.days @> to_jsonb(EXTRACT(ISODOW FROM d)::integer)
                AND d::date <= (now() AT TIME ZONE ?)::date) AS plan
            SQL;
        $rows = DB::query()->fromRaw($plan, [$timezone, $from, $to, $org, $timezone]);
        $this->search($rows, $filter, ['plan.agent', 'plan.shift']);
        $t = (clone $rows)->selectRaw('COALESCE(SUM(scheduled_minutes), 0) AS scheduled, COALESCE(SUM(LEAST(clocked_minutes, scheduled_minutes)), 0) AS covered, COUNT(*) AS shifts')->first();
        $metrics = [$this->metric('Scheduled shifts', $t->shifts), $this->metric('Scheduled minutes', $t->scheduled),
            $this->metric('Adherence', $this->percentage((int) $t->covered, (int) $t->scheduled))];
        $query = $rows->orderByDesc('plan.day')->orderBy('plan.agent')->selectRaw(
            'plan.user_id, plan.agent, plan.day, plan.shift, plan.scheduled_minutes, plan.clocked_minutes,
             ROUND(100.0 * LEAST(plan.clocked_minutes, plan.scheduled_minutes) / NULLIF(plan.scheduled_minutes, 0), 1)::float8 AS adherence_percent');

        return [$query, ['user_id' => 'Agent ID', 'agent' => 'Agent', 'day' => 'Day', 'shift' => 'Shift',
            'scheduled_minutes' => 'Scheduled minutes', 'clocked_minutes' => 'Clocked minutes', 'adherence_percent' => 'Adherence %'], $metrics, []];
    }

    private function period(Builder $query, string|\Illuminate\Database\Query\Expression $field, array $window): void
    {
        $query->where($field, '>=', $window[0])->where($field, '<', $window[1]);
    }

    private function search(Builder $query, array $filter, array $columns): void
    {
        if (!isset($filter['search'])) {
            return;
        }
        $pattern = '%'.addcslashes($filter['search'], '\\%_').'%';
        $query->where(function (Builder $search) use ($columns, $pattern): void {
            foreach ($columns as $column) {
                $search->orWhereRaw("CAST($column AS text) ILIKE ?", [$pattern]);
            }
        });
    }

    private function metric(string $label, int|string|null $value): array
    {
        return ['label' => $label, 'value' => $value === null || !is_numeric($value) ? $value : (int) $value];
    }

    private function percentage(int $numerator, int $denominator): ?string
    {
        return $denominator ? round(100 * $numerator / $denominator, 1).'%' : null;
    }
}
