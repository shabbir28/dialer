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
    ];

    public const FILTERS = [
        'disposition-summary' => ['category'], 'disposition-report' => ['category', 'search'], 'callbacks' => ['state', 'search'],
        'inbound-sla' => ['queue', 'target'], 'inbound-calls' => ['queue', 'state', 'search'],
        'call-history' => ['state', 'direction', 'search'], 'recordings' => ['direction', 'search'],
        'admin-activity' => ['search'], 'billing-usage' => ['group', 'currency'],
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
