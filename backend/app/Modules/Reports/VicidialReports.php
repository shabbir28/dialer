<?php

declare(strict_types=1);

namespace App\Modules\Reports;

use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The VICIdial Reports menu, computed from this application's own rehearsal calls, sign-in audit events and lead lists.
 * Every report returns the same shape: a title, the notes about what it measures, and one or more tables ("sections").
 */
final class VicidialReports
{
    use MoreVicidialReports;

    private const ROW_LIMIT = 50000;
    private const SIGN_IN = 'identity.session.signed_in';
    private const SIGN_OUT = 'identity.session.signed_out';

    /** report key => [VICIdial title, group] */
    public const REPORTS = [
        'outbound-calling' => ['Outbound Calling Report', 'Outbound'],
        'inbound-calling' => ['Inbound Report', 'Inbound'],
        'inbound-daily' => ['Inbound Daily Report', 'Inbound'],
        'inbound-agents' => ['Inbound Agent Report', 'Inbound'],
        'inbound-callers' => ['Inbound Caller Report', 'Inbound'],
        'inbound-setup' => ['In-Group and DID Overview', 'Inbound'],
        'agent-performance' => ['Agent Performance Detail', 'Agents'],
        'agent-status' => ['Agent Status Detail', 'Agents'],
        'agent-time' => ['Agent Time Detail', 'Agents'],
        'agent-daily' => ['Single Agent Daily', 'Agents'],
        'user-login' => ['User Group Login Report', 'Users'],
        'export-calls' => ['Export Calls Report', 'Export'],
        'team-performance' => ['Team Performance Detail', 'Agents'],
        'user-group-hourly' => ['User Group Hourly Report', 'Users'],
        'lists-overview' => ['Lists Pass Report', 'Lists'],
        'outbound-interval' => ['Outbound Summary Interval Report', 'Outbound'],
        'inbound-hourly' => ['Inbound Summary Hourly Report', 'Inbound'],
        'list-statuses' => ['Lists Campaign Statuses Report', 'Lists'],
        'called-counts' => ['Called Counts List IDs Report', 'Lists'],
        'campaign-statuses' => ['Campaign Status List Report', 'Lists'],
        'lead-source' => ['Outbound Lead Source Report', 'Lists'],
        'performance-comparison' => ['Performance Comparison Report', 'Agents'],
        'agent-days-time' => ['Single Agent Daily Time', 'Agents'],
        'time-sheet' => ['User Time Sheet', 'Users'],
    ];

    /** @param array{from:string,to:string,timezone:string,campaign_ids?:list<int>,user_ids?:list<int>,team_ids?:list<int>} $input */
    public function run(\App\Modules\Identity\User $actor, int $organization, string $report, array $input): array
    {
        [$from, $to] = $this->window($input);
        $users = $this->agents($actor, $organization, $input['campaign_ids'] ?? [], $input['user_ids'] ?? [], $input['team_ids'] ?? []);
        $notes = ['Rehearsal calls recorded by the browser softphone; nothing here comes from production telephony.'];
        if (str_starts_with($report, 'inbound-') && $report !== 'inbound-setup') {
            $notes[] = 'The browser softphone does not record which DID or in-group a call arrived on, so these reports group by day, agent and caller. A missed call is an inbound call with no talk time.';
        }
        $sections = match ($report) {
            'outbound-calling' => $this->calling($organization, $from, $to, $users, 'outbound'),
            'inbound-calling' => $this->calling($organization, $from, $to, $users, 'inbound'),
            'inbound-daily' => $this->inboundDaily($organization, $from, $to, $users, $input['timezone']),
            'inbound-agents' => $this->inboundAgents($organization, $from, $to, $users),
            'inbound-callers' => $this->inboundCallers($organization, $from, $to, $users),
            'inbound-setup' => $this->inboundSetup($organization),
            'agent-performance' => $this->performance($organization, $from, $to, $users),
            'agent-status' => $this->statusDetail($organization, $from, $to, $users),
            'agent-time' => $this->time($organization, $from, $to, $users, $input['timezone']),
            'agent-daily' => $this->daily($organization, $from, $to, $users, $input['timezone']),
            'user-login' => $this->logins($from, $to, $users),
            'export-calls' => $this->export($organization, $from, $to, $users, $input['timezone']),
            'team-performance' => $this->teams($organization, $from, $to, $users),
            'user-group-hourly' => $this->groupHourly($organization, $from, $to, $users, $input['timezone']),
            'lists-overview' => $this->lists($organization),
            'outbound-interval' => $this->outboundInterval($organization, $from, $to, $users),
            'inbound-hourly' => $this->inboundHourly($organization, $from, $to, $users),
            'list-statuses' => $this->listStatuses($organization),
            'called-counts' => $this->calledCounts($organization),
            'campaign-statuses' => $this->campaignStatuses($organization),
            'lead-source' => $this->leadSources($organization),
            'performance-comparison' => $this->performanceComparison($organization, $from, $to, $users),
            'agent-days-time' => $this->agentDays($organization, $from, $to, $users, false),
            'time-sheet' => $this->agentDays($organization, $from, $to, $users, true),
        };

        return [
            'report' => $report, 'title' => self::REPORTS[$report][0], 'notes' => $notes,
            'window' => ['from' => $from->toIso8601String(), 'to' => $to->toIso8601String(), 'timezone' => $input['timezone']],
            'sections' => $sections,
        ];
    }

    /** @return array{0:CarbonImmutable,1:CarbonImmutable} */
    private function window(array $input): array
    {
        $from = CarbonImmutable::createFromFormat('!Y-m-d', $input['from'], $input['timezone']);
        $to = CarbonImmutable::createFromFormat('!Y-m-d', $input['to'], $input['timezone'])->addDay();
        if ($to > $from->addDays(31)) {
            throw ValidationException::withMessages(['to' => ['Choose up to 31 calendar days.']]);
        }

        return [$from, $to];
    }

    /**
     * The members of the workspace the report covers, as id => display name.
     *
     * The user group's "Allowed User Groups" narrow what a member of that group may see (a Super Admin sees everything).
     *
     * @param list<int> $campaigns
     * @param list<int> $selected
     * @param list<int> $teams
     * @return array<int,string>
     */
    private function agents(\App\Modules\Identity\User $actor, int $organization, array $campaigns, array $selected, array $teams): array
    {
        $viewable = $actor->isSuperAdmin() ? [] : array_map('intval', \App\Modules\Organizations\GroupVicidial::forMember($organization, $actor->id)['lists']['admin_viewable_groups'] ?? []);
        // A campaign includes the people assigned to any of its user groups (campaign records with a parent).
        if ($campaigns !== []) {
            $campaigns = array_values(array_unique([...$campaigns, ...DB::table('campaigns')->where('organization_id', $organization)->whereIn('parent_id', $campaigns)->pluck('id')->map(fn ($id): int => (int) $id)->all()]));
        }

        return DB::table('organization_memberships as m')->join('users as u', 'u.id', '=', 'm.user_id')
            ->where('m.organization_id', $organization)->whereNull('u.deleted_at')
            ->when($viewable !== [], fn ($q) => $q->whereIn('m.team_id', $viewable))
            ->when($teams !== [], fn ($q) => $q->whereIn('m.team_id', $teams))
            ->when($campaigns !== [], fn ($q) => $q->whereIn('m.user_id', DB::table('campaign_assignments')
                ->where('organization_id', $organization)->whereIn('campaign_id', $campaigns)->select('user_id')))
            ->when($selected !== [], fn ($q) => $q->whereIn('m.user_id', $selected))
            ->orderBy('u.name')->pluck('u.name', 'u.id')->all();
    }

    /** @param array<int,string> $users */
    private function calls(int $organization, CarbonImmutable $from, CarbonImmutable $to, array $users, ?string $direction = null): Collection
    {
        return DB::table('softphone_calls')->where('organization_id', $organization)
            ->whereIn('user_id', $users === [] ? [0] : array_keys($users))->where('started_at', '>=', $from)->where('started_at', '<', $to)
            ->when($direction !== null, fn ($q) => $q->where('direction', $direction))
            ->orderBy('started_at')->limit(self::ROW_LIMIT)
            ->get(['id', 'user_id', 'direction', 'number', 'outcome', 'disposition', 'disposition_snapshot', 'duration_seconds', 'started_at', 'transferred_to'])
            ->map(function ($c): object {
                $c->status = (string) ((json_decode((string) $c->disposition_snapshot, true) ?: [])['code'] ?? $c->disposition ?? $this->unsaved($c->outcome));
                $c->seconds = (int) $c->duration_seconds;
                $c->at = CarbonImmutable::parse($c->started_at);

                return $c;
            });
    }

    private function unsaved(string $outcome): string
    {
        return match ($outcome) {
            'completed' => 'A', 'cancelled' => 'NA', 'declined' => 'B', default => strtoupper(substr($outcome, 0, 6)),
        };
    }

    private function column(string $key, string $label, string $type = 'text'): array
    {
        return ['key' => $key, 'label' => $label, 'type' => $type];
    }

    private function section(string $title, array $columns, array $rows, ?array $totals = null): array
    {
        return ['title' => $title, 'columns' => $columns, 'rows' => $rows, 'totals' => $totals];
    }

    private function hms(int $seconds): string
    {
        return sprintf('%d:%02d:%02d', intdiv($seconds, 3600), intdiv($seconds % 3600, 60), $seconds % 60);
    }

    private function calling(int $org, CarbonImmutable $from, CarbonImmutable $to, array $users, string $direction): array
    {
        $calls = $this->calls($org, $from, $to, $users, $direction);
        $total = $calls->count();
        $talk = $calls->sum('seconds');
        $by = $calls->groupBy('status')->map(fn (Collection $g, string $status): array => [
            'status' => $status, 'calls' => $g->count(), 'talk' => $this->hms((int) $g->sum('seconds')),
            'average' => $this->hms((int) round($g->avg('seconds') ?? 0)), 'percent' => $total ? round(100 * $g->count() / $total, 1) : 0,
        ])->sortByDesc('calls')->values()->all();
        $lengths = [['0-10 sec', 0, 10], ['10-30 sec', 10, 30], ['30-60 sec', 30, 60], ['1-2 min', 60, 120], ['2-5 min', 120, 300], ['5+ min', 300, PHP_INT_MAX]];
        $length = array_map(fn (array $b): array => ['bucket' => $b[0],
            'calls' => $calls->filter(fn ($c): bool => $c->seconds >= $b[1] && $c->seconds < $b[2])->count()], $lengths);
        $hours = $calls->groupBy(fn ($c): string => $c->at->setTimezone($from->getTimezone())->format('H'))->map(fn (Collection $g, string $h): array => [
            'hour' => $h.':00', 'calls' => $g->count(), 'talk' => $this->hms((int) $g->sum('seconds'))])->sortKeys()->values()->all();

        return [
            $this->section('Totals', [$this->column('metric', 'Measure'), $this->column('value', 'Value')], [
                ['metric' => 'Total calls', 'value' => $total],
                ['metric' => 'Answered (talk > 0s)', 'value' => $calls->filter(fn ($c): bool => $c->seconds > 0)->count()],
                ['metric' => 'Total talk time', 'value' => $this->hms((int) $talk)],
                ['metric' => 'Average call length', 'value' => $this->hms($total ? (int) round($talk / $total) : 0)],
                ['metric' => 'Agents who called', 'value' => $calls->pluck('user_id')->unique()->count()],
            ]),
            $this->section('Call statuses', [$this->column('status', 'Status'), $this->column('calls', 'Calls', 'number'),
                $this->column('percent', '% of calls', 'number'), $this->column('talk', 'Talk time'), $this->column('average', 'Average')],
                $by, ['status' => 'TOTAL', 'calls' => $total, 'percent' => $total ? 100 : 0, 'talk' => $this->hms((int) $talk), 'average' => '']),
            $this->section('Call length', [$this->column('bucket', 'Length'), $this->column('calls', 'Calls', 'number')], $length),
            $this->section('Calls per hour', [$this->column('hour', 'Hour'), $this->column('calls', 'Calls', 'number'), $this->column('talk', 'Talk time')], $hours),
        ];
    }

    private function performance(int $org, CarbonImmutable $from, CarbonImmutable $to, array $users): array
    {
        $calls = $this->calls($org, $from, $to, $users)->groupBy('user_id');
        $rows = [];
        foreach ($users as $id => $name) {
            $g = $calls->get($id, collect());
            $n = $g->count();
            $rows[] = ['agent' => $name, 'calls' => $n, 'outbound' => $g->where('direction', 'outbound')->count(),
                'inbound' => $g->where('direction', 'inbound')->count(),
                'answered' => $g->filter(fn ($c): bool => $c->seconds > 0)->count(), 'talk' => $this->hms((int) $g->sum('seconds')),
                'average' => $this->hms($n ? (int) round($g->avg('seconds')) : 0), 'longest' => $this->hms((int) ($g->max('seconds') ?? 0)),
                'transfers' => $g->filter(fn ($c): bool => $c->transferred_to !== null)->count(),
                '_s' => (int) $g->sum('seconds')];
        }
        $rows = array_values(array_filter($rows, fn (array $r): bool => $r['calls'] > 0));
        usort($rows, fn ($a, $b): int => $b['calls'] <=> $a['calls']);
        $totals = ['agent' => 'TOTAL', 'calls' => array_sum(array_column($rows, 'calls')), 'outbound' => array_sum(array_column($rows, 'outbound')),
            'inbound' => array_sum(array_column($rows, 'inbound')), 'answered' => array_sum(array_column($rows, 'answered')),
            'talk' => $this->hms(array_sum(array_column($rows, '_s'))), 'average' => '', 'longest' => '', 'transfers' => array_sum(array_column($rows, 'transfers'))];
        $rows = array_map(fn (array $r): array => array_diff_key($r, ['_s' => 1]), $rows);

        return [$this->section('Agent performance', [$this->column('agent', 'Agent'), $this->column('calls', 'Calls', 'number'),
            $this->column('outbound', 'Outbound', 'number'), $this->column('inbound', 'Inbound', 'number'), $this->column('answered', 'Answered', 'number'),
            $this->column('talk', 'Talk time'), $this->column('average', 'Avg talk'), $this->column('longest', 'Longest'),
            $this->column('transfers', 'Transfers', 'number')], $rows, $totals)];
    }

    private function statusDetail(int $org, CarbonImmutable $from, CarbonImmutable $to, array $users): array
    {
        $calls = $this->calls($org, $from, $to, $users);
        $statuses = $calls->pluck('status')->unique()->sort()->values()->all();
        $columns = [$this->column('agent', 'Agent'), $this->column('calls', 'Calls', 'number'), $this->column('talk', 'Talk time')];
        foreach ($statuses as $s) {
            $columns[] = $this->column('s_'.$s, $s, 'number');
        }
        $rows = [];
        foreach ($calls->groupBy('user_id') as $id => $g) {
            $row = ['agent' => $users[$id] ?? '#'.$id, 'calls' => $g->count(), 'talk' => $this->hms((int) $g->sum('seconds'))];
            foreach ($statuses as $s) {
                $row['s_'.$s] = $g->where('status', $s)->count();
            }
            $rows[] = $row;
        }
        usort($rows, fn ($a, $b): int => strcmp($a['agent'], $b['agent']));
        $totals = ['agent' => 'TOTAL', 'calls' => $calls->count(), 'talk' => $this->hms((int) $calls->sum('seconds'))];
        foreach ($statuses as $s) {
            $totals['s_'.$s] = $calls->where('status', $s)->count();
        }

        return [$this->section('Calls by agent and status', $columns, $rows, $totals)];
    }

    /** @return list<array{user:int,from:CarbonImmutable,to:?CarbonImmutable}> */
    private function sessions(CarbonImmutable $from, CarbonImmutable $to, array $users): array
    {
        $events = DB::table('identity_audit_events')->whereIn('action', [self::SIGN_IN, self::SIGN_OUT])
            ->whereIn('resource_id', array_map('strval', $users === [] ? [0] : array_keys($users)))
            ->where('created_at', '>=', $from)->where('created_at', '<', $to)->orderBy('created_at')->limit(self::ROW_LIMIT)
            ->get(['action', 'resource_id', 'created_at']);
        $open = [];
        $out = [];
        foreach ($events as $e) {
            $id = (int) $e->resource_id;
            $at = CarbonImmutable::parse($e->created_at);
            if ($e->action === self::SIGN_IN) {
                if (isset($open[$id])) {
                    $out[] = ['user' => $id, 'from' => $open[$id], 'to' => null];
                }
                $open[$id] = $at;
            } elseif (isset($open[$id])) {
                $out[] = ['user' => $id, 'from' => $open[$id], 'to' => $at];
                unset($open[$id]);
            }
        }
        foreach ($open as $id => $at) {
            $out[] = ['user' => $id, 'from' => $at, 'to' => null];
        }

        return $out;
    }

    private function time(int $org, CarbonImmutable $from, CarbonImmutable $to, array $users, string $tz): array
    {
        $calls = $this->calls($org, $from, $to, $users)->groupBy('user_id');
        $sessions = collect($this->sessions($from, $to, $users))->groupBy('user');
        $rows = [];
        foreach ($users as $id => $name) {
            $s = $sessions->get($id, collect());
            $g = $calls->get($id, collect());
            if ($s->isEmpty() && $g->isEmpty()) {
                continue;
            }
            $logged = (int) $s->filter(fn (array $x): bool => $x['to'] !== null)->sum(fn (array $x): int => $x['to']->diffInSeconds($x['from']));
            $talk = (int) $g->sum('seconds');
            $rows[] = ['agent' => $name, 'logins' => $s->count(), 'first' => $s->min('from')?->setTimezone($tz)->format('Y-m-d H:i:s') ?? '',
                'last' => $s->filter(fn (array $x): bool => $x['to'] !== null)->max('to')?->setTimezone($tz)->format('Y-m-d H:i:s') ?? '',
                'logged' => $this->hms($logged), 'calls' => $g->count(), 'talk' => $this->hms($talk),
                'idle' => $logged > 0 ? $this->hms(max(0, $logged - $talk)) : '', '_l' => $logged, '_t' => $talk];
        }
        $totals = ['agent' => 'TOTAL', 'logins' => array_sum(array_column($rows, 'logins')), 'first' => '', 'last' => '',
            'logged' => $this->hms(array_sum(array_column($rows, '_l'))), 'calls' => array_sum(array_column($rows, 'calls')),
            'talk' => $this->hms(array_sum(array_column($rows, '_t'))), 'idle' => ''];
        $rows = array_map(fn (array $r): array => array_diff_key($r, ['_l' => 1, '_t' => 1]), $rows);

        return [$this->section('Agent time', [$this->column('agent', 'Agent'), $this->column('logins', 'Logins', 'number'),
            $this->column('first', 'First login'), $this->column('last', 'Last logout'), $this->column('logged', 'Time logged in'),
            $this->column('calls', 'Calls', 'number'), $this->column('talk', 'Talk time'), $this->column('idle', 'Not on a call')], $rows, $totals)];
    }

    private function daily(int $org, CarbonImmutable $from, CarbonImmutable $to, array $users, string $tz): array
    {
        $calls = $this->calls($org, $from, $to, $users);
        $sections = [];
        foreach ($calls->groupBy('user_id') as $id => $g) {
            $rows = $g->groupBy(fn ($c): string => $c->at->setTimezone($tz)->format('Y-m-d'))->map(fn (Collection $d, string $day): array => [
                'day' => $day, 'calls' => $d->count(), 'answered' => $d->filter(fn ($c): bool => $c->seconds > 0)->count(),
                'talk' => $this->hms((int) $d->sum('seconds')), 'average' => $this->hms((int) round($d->avg('seconds')))])->sortKeys()->values()->all();
            $sections[] = $this->section($users[$id] ?? '#'.$id, [$this->column('day', 'Date'), $this->column('calls', 'Calls', 'number'),
                $this->column('answered', 'Answered', 'number'), $this->column('talk', 'Talk time'), $this->column('average', 'Avg talk')], $rows,
                ['day' => 'TOTAL', 'calls' => $g->count(), 'answered' => $g->filter(fn ($c): bool => $c->seconds > 0)->count(),
                    'talk' => $this->hms((int) $g->sum('seconds')), 'average' => '']);
        }

        return $sections;
    }

    private function logins(CarbonImmutable $from, CarbonImmutable $to, array $users): array
    {
        $rows = collect($this->sessions($from, $to, $users))->sortBy(fn (array $s): int => $s['from']->getTimestamp())->map(fn (array $s): array => [
            'agent' => $users[$s['user']] ?? '#'.$s['user'], 'login' => $s['from']->toIso8601String(),
            'logout' => $s['to']?->toIso8601String() ?? '', 'length' => $s['to'] ? $this->hms($s['to']->diffInSeconds($s['from'])) : 'still signed in'])->values()->all();

        return [$this->section('Logins', [$this->column('agent', 'Agent'), $this->column('login', 'Login', 'datetime'),
            $this->column('logout', 'Logout', 'datetime'), $this->column('length', 'Session length')], $rows)];
    }

    private function export(int $org, CarbonImmutable $from, CarbonImmutable $to, array $users, string $tz): array
    {
        $rows = $this->calls($org, $from, $to, $users)->map(fn ($c): array => [
            'date' => $c->at->setTimezone($tz)->format('Y-m-d H:i:s'), 'agent' => $users[$c->user_id] ?? '#'.$c->user_id,
            'direction' => $c->direction, 'number' => $c->number, 'status' => $c->status, 'seconds' => $c->seconds,
            'transferred_to' => $c->transferred_to ?? ''])->reverse()->values()->all();

        return [$this->section('Calls', [$this->column('date', 'Call date'), $this->column('agent', 'Agent'), $this->column('direction', 'Direction'),
            $this->column('number', 'Phone number'), $this->column('status', 'Status'), $this->column('seconds', 'Seconds', 'number'),
            $this->column('transferred_to', 'Transferred to')], $rows)];
    }

    /** @param array<int,string> $users @return array<int, array{id:?int,name:string}> user id => group */
    private function groupsOf(int $organization, array $users): array
    {
        $names = DB::table('organization_teams')->where('organization_id', $organization)->pluck('name', 'id');
        $out = [];
        foreach (DB::table('organization_memberships')->where('organization_id', $organization)->whereIn('user_id', $users === [] ? [0] : array_keys($users))->pluck('team_id', 'user_id') as $user => $team) {
            $out[(int) $user] = ['id' => $team === null ? null : (int) $team, 'name' => $team === null ? '---NONE---' : (string) ($names[$team] ?? '#'.$team)];
        }

        return $out;
    }

    private function teams(int $org, CarbonImmutable $from, CarbonImmutable $to, array $users): array
    {
        $groups = $this->groupsOf($org, $users);
        $calls = $this->calls($org, $from, $to, $users)->groupBy(fn ($c): string => $groups[$c->user_id]['name'] ?? '---NONE---');
        $members = collect($users)->groupBy(fn ($name, $id): string => $groups[$id]['name'] ?? '---NONE---');
        $rows = [];
        foreach ($members as $group => $people) {
            $g = $calls->get($group, collect());
            $n = $g->count();
            $rows[] = ['group' => $group, 'agents' => $people->count(), 'active_agents' => $g->pluck('user_id')->unique()->count(), 'calls' => $n,
                'answered' => $g->filter(fn ($c): bool => $c->seconds > 0)->count(), 'talk' => $this->hms((int) $g->sum('seconds')),
                'average' => $this->hms($n ? (int) round($g->avg('seconds')) : 0), '_s' => (int) $g->sum('seconds')];
        }
        usort($rows, fn ($a, $b): int => $b['calls'] <=> $a['calls'] ?: strcmp($a['group'], $b['group']));
        $totals = ['group' => 'TOTAL', 'agents' => array_sum(array_column($rows, 'agents')), 'active_agents' => array_sum(array_column($rows, 'active_agents')),
            'calls' => array_sum(array_column($rows, 'calls')), 'answered' => array_sum(array_column($rows, 'answered')), 'talk' => $this->hms(array_sum(array_column($rows, '_s'))), 'average' => ''];
        $rows = array_map(fn (array $r): array => array_diff_key($r, ['_s' => 1]), $rows);

        return [$this->section('Performance by user group', [$this->column('group', 'User group'), $this->column('agents', 'Agents', 'number'),
            $this->column('active_agents', 'Agents who called', 'number'), $this->column('calls', 'Calls', 'number'), $this->column('answered', 'Answered', 'number'),
            $this->column('talk', 'Talk time'), $this->column('average', 'Avg talk')], $rows, $totals)];
    }

    private function groupHourly(int $org, CarbonImmutable $from, CarbonImmutable $to, array $users, string $tz): array
    {
        $groups = $this->groupsOf($org, $users);
        $calls = $this->calls($org, $from, $to, $users);
        $names = collect($groups)->pluck('name')->unique()->sort()->values()->all();
        $columns = [$this->column('hour', 'Hour')];
        foreach ($names as $i => $name) {
            $columns[] = $this->column('g'.$i, $name, 'number');
        }
        $columns[] = $this->column('total', 'Total', 'number');
        $rows = [];
        $byHour = $calls->groupBy(fn ($c): string => $c->at->setTimezone($tz)->format('H'))->sortKeys();
        $totals = ['hour' => 'TOTAL', 'total' => $calls->count()];
        foreach ($names as $i => $name) {
            $totals['g'.$i] = $calls->filter(fn ($c): bool => ($groups[$c->user_id]['name'] ?? '---NONE---') === $name)->count();
        }
        foreach ($byHour as $hour => $g) {
            $row = ['hour' => $hour.':00', 'total' => $g->count()];
            foreach ($names as $i => $name) {
                $row['g'.$i] = $g->filter(fn ($c): bool => ($groups[$c->user_id]['name'] ?? '---NONE---') === $name)->count();
            }
            $rows[] = $row;
        }

        return [$this->section('Calls per hour by user group', $columns, $rows, $totals)];
    }

    private function lists(int $organization): array
    {
        $rows = DB::table('lead_lists as l')->leftJoin('lead_records as r', fn ($j) => $j->on('r.list_id', '=', 'l.id')->whereNull('r.deleted_at'))
            ->where('l.organization_id', $organization)->whereNull('l.deleted_at')->groupBy('l.id', 'l.name')->orderBy('l.id')
            ->selectRaw('l.id, l.name, count(r.id)::integer as leads')->get()
            ->map(fn ($r): array => ['id' => (int) $r->id, 'name' => (string) $r->name, 'leads' => (int) $r->leads])->all();

        return [$this->section('Lead lists', [$this->column('id', 'List ID', 'number'), $this->column('name', 'List name'),
            $this->column('leads', 'Leads', 'number')], $rows, ['id' => '', 'name' => 'TOTAL', 'leads' => array_sum(array_column($rows, 'leads'))])];
    }

    private function inboundDaily(int $org, CarbonImmutable $from, CarbonImmutable $to, array $users, string $zone): array
    {
        $calls = $this->calls($org, $from, $to, $users, 'inbound');
        $rows = [];
        foreach ($calls->groupBy(fn ($c): string => $c->at->setTimezone($from->getTimezone())->format('Y-m-d'))->sortKeys() as $day => $g) {
            $answered = $g->filter(fn ($c): bool => $c->seconds > 0);
            $rows[] = ['day' => $day, 'calls' => $g->count(), 'answered' => $answered->count(), 'missed' => $g->count() - $answered->count(),
                'answer_rate' => round(100 * $answered->count() / $g->count(), 1), 'talk' => $this->hms((int) $g->sum('seconds')),
                'average' => $this->hms($answered->count() ? (int) round($answered->sum('seconds') / $answered->count()) : 0), 'longest' => $this->hms((int) $g->max('seconds'))];
        }
        $answered = array_sum(array_column($rows, 'answered'));
        $total = array_sum(array_column($rows, 'calls'));

        return [$this->section('Inbound calls per day', [$this->column('day', 'Day'), $this->column('calls', 'Calls', 'number'), $this->column('answered', 'Answered', 'number'),
            $this->column('missed', 'Missed', 'number'), $this->column('answer_rate', '% answered', 'number'), $this->column('talk', 'Talk time'),
            $this->column('average', 'Average talk'), $this->column('longest', 'Longest')], $rows,
            ['day' => 'TOTAL', 'calls' => $total, 'answered' => $answered, 'missed' => $total - $answered, 'answer_rate' => $total ? round(100 * $answered / $total, 1) : 0,
                'talk' => $this->hms((int) $calls->sum('seconds')), 'average' => '', 'longest' => $this->hms((int) $calls->max('seconds'))])];
    }

    private function inboundAgents(int $org, CarbonImmutable $from, CarbonImmutable $to, array $users): array
    {
        $calls = $this->calls($org, $from, $to, $users, 'inbound')->groupBy('user_id');
        $rows = [];
        foreach ($users as $id => $name) {
            $g = $calls->get($id, collect());
            $answered = $g->filter(fn ($c): bool => $c->seconds > 0);
            $rows[] = ['agent' => $name, 'calls' => $g->count(), 'answered' => $answered->count(), 'missed' => $g->count() - $answered->count(),
                'talk' => $this->hms((int) $g->sum('seconds')), 'average' => $this->hms($answered->count() ? (int) round($answered->sum('seconds') / $answered->count()) : 0),
                'longest' => $this->hms((int) $g->max('seconds'))];
        }
        usort($rows, fn (array $a, array $b): int => $b['calls'] <=> $a['calls']);

        return [$this->section('Inbound calls per agent', [$this->column('agent', 'Agent'), $this->column('calls', 'Calls', 'number'), $this->column('answered', 'Answered', 'number'),
            $this->column('missed', 'Missed', 'number'), $this->column('talk', 'Talk time'), $this->column('average', 'Average talk'), $this->column('longest', 'Longest')], $rows,
            ['agent' => 'TOTAL', 'calls' => array_sum(array_column($rows, 'calls')), 'answered' => array_sum(array_column($rows, 'answered')), 'missed' => array_sum(array_column($rows, 'missed')),
                'talk' => $this->hms((int) $this->calls($org, $from, $to, $users, 'inbound')->sum('seconds')), 'average' => '', 'longest' => ''])];
    }

    private function inboundCallers(int $org, CarbonImmutable $from, CarbonImmutable $to, array $users): array
    {
        $rows = $this->calls($org, $from, $to, $users, 'inbound')->groupBy(fn ($c): string => substr((string) preg_replace('/\D/', '', (string) $c->number), -10) ?: (string) $c->number)
            ->map(function (Collection $g, string $number): array {
                $answered = $g->filter(fn ($c): bool => $c->seconds > 0)->count();

                return ['caller' => $number, 'calls' => $g->count(), 'answered' => $answered, 'missed' => $g->count() - $answered, 'talk' => $this->hms((int) $g->sum('seconds')),
                    'last_call' => $g->max('at')->toIso8601String()];
            })->sortByDesc('calls')->take(200)->values()->all();

        return [$this->section('Callers (last 10 digits, most calls first, up to 200)', [$this->column('caller', 'Caller'), $this->column('calls', 'Calls', 'number'),
            $this->column('answered', 'Answered', 'number'), $this->column('missed', 'Missed', 'number'), $this->column('talk', 'Talk time'), $this->column('last_call', 'Last call', 'datetime')], $rows)];
    }

    /** Configuration, not calls: what the inbound side is set up to do. */
    private function inboundSetup(int $org): array
    {
        $groups = DB::table('inbound_groups as g')->where('g.organization_id', $org)->orderBy('g.code')
            ->selectRaw("g.code, g.name, g.active, g.settings, (select count(*) from inbound_group_agents a where a.inbound_group_id = g.id)::integer as agents")->get()
            ->map(function ($g): array {
                $settings = \App\Modules\Inbound\InboundGroupSettings::resolve(json_decode((string) $g->settings, true) ?: []);

                return ['code' => $g->code, 'name' => $g->name, 'active' => $g->active ? 'Y' : 'N', 'priority' => $settings['queue_priority'], 'call_time' => $settings['call_time_id'], 'agents' => (int) $g->agents];
            })->all();
        $records = DB::table('configuration_records')->where('organization_id', $org)->where('kind', \App\Modules\Inbound\DidVicidial::KIND)->get()->keyBy('name');
        $dids = DB::table('inbound_destinations')->where('organization_id', $org)->where('kind', 'did')->orderBy('name')->get()->map(function ($d) use ($records): array {
            $f = json_decode((string) ($records->get((string) $d->id)->fields ?? '{}'), true) ?: [];

            return ['did' => preg_match('/^did_([1-9][0-9]{6,14})$/D', $d->code, $m) === 1 ? '+'.$m[1] : $d->code, 'description' => (string) ($f['did_description'] ?? $d->name),
                'active' => (string) ($f['did_active'] ?? 'Y'), 'route' => (string) ($f['did_route'] ?? 'AGENT'),
                'target' => (string) ($f[match ($f['did_route'] ?? 'AGENT') { 'IN_GROUP' => 'group_id', 'CALLMENU' => 'menu_id', 'EXTEN' => 'extension', 'PHONE' => 'phone', 'AGENT' => 'user', default => 'voicemail_ext' }] ?? '')];
        })->all();
        $menus = DB::table('call_menus')->where('organization_id', $org)->orderBy('code')->get(['code', 'name', 'options'])
            ->map(fn ($m): array => ['code' => $m->code, 'name' => $m->name, 'options' => count(json_decode((string) $m->options, true) ?: [])])->all();

        return [
            $this->section('In-groups', [$this->column('code', 'In-group'), $this->column('name', 'Name'), $this->column('active', 'Active'), $this->column('priority', 'Priority'),
                $this->column('call_time', 'Call time'), $this->column('agents', 'Agents', 'number')], $groups),
            $this->section('DIDs', [$this->column('did', 'DID'), $this->column('description', 'Description'), $this->column('active', 'Active'), $this->column('route', 'Route'), $this->column('target', 'Goes to')], $dids),
            $this->section('Call menus', [$this->column('code', 'Menu'), $this->column('name', 'Name'), $this->column('options', 'Options', 'number')], $menus),
        ];
    }
}
