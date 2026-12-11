<?php

declare(strict_types=1);

namespace App\Modules\Reports;

use App\Modules\CallControl\PhoneNumber;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** The lead, interval and comparison reports of the VICIdial Reports menu. Used by VicidialReports, which owns the shared helpers. */
trait MoreVicidialReports
{
    private function outboundInterval(int $org, CarbonImmutable $from, CarbonImmutable $to, array $users): array
    {
        $calls = $this->calls($org, $from, $to, $users, 'outbound');
        $rows = [];
        foreach ($calls->groupBy(function ($c) use ($from): string {
            $local = $c->at->setTimezone($from->getTimezone());

            return $local->format('H:').($local->minute < 30 ? '00' : '30');
        })->sortKeys() as $slot => $g) {
            $answered = $g->filter(fn ($c): bool => $c->seconds > 0);
            $rows[] = ['interval' => $slot, 'calls' => $g->count(), 'answered' => $answered->count(), 'not_answered' => $g->count() - $answered->count(),
                'talk' => $this->hms((int) $g->sum('seconds')), 'average' => $this->hms($answered->count() ? (int) round($answered->sum('seconds') / $answered->count()) : 0)];
        }

        return [$this->section('Outbound calls by 30 minute interval', [$this->column('interval', 'Interval starting'), $this->column('calls', 'Calls', 'number'),
            $this->column('answered', 'Answered', 'number'), $this->column('not_answered', 'Not answered', 'number'), $this->column('talk', 'Talk time'), $this->column('average', 'Average talk')], $rows,
            ['interval' => 'TOTAL', 'calls' => $calls->count(), 'answered' => $calls->filter(fn ($c): bool => $c->seconds > 0)->count(),
                'not_answered' => $calls->filter(fn ($c): bool => $c->seconds === 0)->count(), 'talk' => $this->hms((int) $calls->sum('seconds')), 'average' => ''])];
    }

    private function inboundHourly(int $org, CarbonImmutable $from, CarbonImmutable $to, array $users): array
    {
        $calls = $this->calls($org, $from, $to, $users, 'inbound');
        $rows = [];
        foreach (range(0, 23) as $hour) {
            $g = $calls->filter(fn ($c): bool => (int) $c->at->setTimezone($from->getTimezone())->format('G') === $hour);
            $answered = $g->filter(fn ($c): bool => $c->seconds > 0);
            $rows[] = ['hour' => sprintf('%02d:00', $hour), 'calls' => $g->count(), 'answered' => $answered->count(), 'missed' => $g->count() - $answered->count(),
                'talk' => $this->hms((int) $g->sum('seconds')), 'average' => $this->hms($answered->count() ? (int) round($answered->sum('seconds') / $answered->count()) : 0)];
        }
        $answered = $calls->filter(fn ($c): bool => $c->seconds > 0)->count();

        return [$this->section('Inbound calls by hour', [$this->column('hour', 'Hour'), $this->column('calls', 'Calls', 'number'), $this->column('answered', 'Answered', 'number'),
            $this->column('missed', 'Missed', 'number'), $this->column('talk', 'Talk time'), $this->column('average', 'Average talk')], $rows,
            ['hour' => 'TOTAL', 'calls' => $calls->count(), 'answered' => $answered, 'missed' => $calls->count() - $answered, 'talk' => $this->hms((int) $calls->sum('seconds')), 'average' => ''])];
    }

    /**
     * Every lead of the workspace with its list, campaign, called count and status: NEW until it is called, then the status of its latest call.
     *
     * @return Collection<int, array{list_id:int,list:string,campaign:string,campaign_id:int,called:int,status:string,source:string,vendor:string}>
     */
    public function leadStates(int $org): Collection
    {
        $byNumber = [];
        foreach (DB::table('softphone_calls')->where('organization_id', $org)->where('direction', 'outbound')->orderBy('started_at')->limit(self::ROW_LIMIT * 4)
            ->get(['number', 'outcome', 'disposition', 'disposition_snapshot']) as $c) {
            $digits = PhoneNumber::digits((string) $c->number);
            $byNumber[$digits] = ['count' => ($byNumber[$digits]['count'] ?? 0) + 1,
                'status' => (string) ((json_decode((string) $c->disposition_snapshot, true) ?: [])['code'] ?? $c->disposition ?? $this->unsaved($c->outcome))];
        }
        $campaigns = DB::table('campaigns')->where('organization_id', $org)->pluck('name', 'id')->all();
        $listCampaign = [];
        $listCampaignId = [];
        foreach (DB::table('configuration_records')->where('organization_id', $org)->where('kind', 'list-preferences')->whereNull('deleted_at')->get(['name', 'fields']) as $p) {
            $id = (int) (json_decode((string) $p->fields, true)['campaign_id'] ?? 0);
            $listCampaign[(int) $p->name] = $campaigns[$id] ?? 'Not on a campaign';
            $listCampaignId[(int) $p->name] = $id;
        }

        return DB::table('lead_records as r')->join('lead_lists as l', 'l.id', '=', 'r.list_id')->where('r.organization_id', $org)->whereNull('r.deleted_at')->whereNull('l.deleted_at')
            ->orderBy('r.id')->limit(self::ROW_LIMIT * 4)->get(['r.id', 'r.list_id', 'l.name', 'r.attributes'])
            ->mapWithKeys(function ($r) use ($byNumber, $listCampaign, $listCampaignId): array {
                $a = json_decode((string) $r->attributes, true) ?: [];
                $seen = $byNumber[PhoneNumber::digits((string) ($a['phone_number'] ?? ''))] ?? null;

                return [(int) $r->id => ['list_id' => (int) $r->list_id, 'list' => (string) $r->name, 'campaign' => $listCampaign[(int) $r->list_id] ?? 'Not on a campaign', 'campaign_id' => $listCampaignId[(int) $r->list_id] ?? 0,
                    'called' => $seen['count'] ?? 0, 'status' => $seen['status'] ?? 'NEW', 'source' => (string) ($a['source_id'] ?? ''), 'vendor' => (string) ($a['vendor_lead_code'] ?? '')]];
            });
    }

    /** One row per group with a count column for each status, and totals. */
    private function statusMatrix(string $title, string $groupLabel, Collection $leads, callable $group): array
    {
        $statuses = $leads->pluck('status')->unique()->sort()->values()->all();
        $columns = [$this->column('group', $groupLabel), $this->column('leads', 'Leads', 'number')];
        foreach ($statuses as $s) {
            $columns[] = $this->column('s_'.$s, $s, 'number');
        }
        $rows = [];
        foreach ($leads->groupBy($group)->sortKeys() as $name => $g) {
            $row = ['group' => $name === '' ? '(none)' : (string) $name, 'leads' => $g->count()];
            foreach ($statuses as $s) {
                $row['s_'.$s] = $g->where('status', $s)->count();
            }
            $rows[] = $row;
        }
        $totals = ['group' => 'TOTAL', 'leads' => $leads->count()];
        foreach ($statuses as $s) {
            $totals['s_'.$s] = $leads->where('status', $s)->count();
        }

        return [$this->section($title, $columns, $rows, $totals)];
    }

    private function listStatuses(int $org): array
    {
        return $this->statusMatrix('Lead statuses by list', 'List', $this->leadStates($org), fn (array $l): string => $l['list_id'].' - '.$l['list']);
    }

    private function campaignStatuses(int $org): array
    {
        return $this->statusMatrix('Lead statuses by campaign', 'Campaign', $this->leadStates($org), fn (array $l): string => $l['campaign']);
    }

    private function leadSources(int $org): array
    {
        $leads = $this->leadStates($org);

        return [...$this->statusMatrix('Lead statuses by source ID', 'Source ID', $leads, fn (array $l): string => $l['source']),
            ...$this->statusMatrix('Lead statuses by vendor lead code', 'Vendor lead code', $leads, fn (array $l): string => $l['vendor'])];
    }

    private function calledCounts(int $org): array
    {
        $leads = $this->leadStates($org);
        $buckets = [0 => '0', 1 => '1', 2 => '2', 3 => '3', 4 => '4', 5 => '5', 6 => '6', 7 => '7', 8 => '8', 9 => '9', 10 => '10+'];
        $columns = [$this->column('list', 'List'), $this->column('leads', 'Leads', 'number')];
        foreach ($buckets as $n => $label) {
            $columns[] = $this->column('c'.$n, 'Called '.$label, 'number');
        }
        $rows = [];
        foreach ($leads->groupBy(fn (array $l): string => $l['list_id'].' - '.$l['list'])->sortKeys() as $name => $g) {
            $row = ['list' => $name, 'leads' => $g->count()];
            foreach ($buckets as $n => $label) {
                $row['c'.$n] = $g->filter(fn (array $l): bool => min($l['called'], 10) === $n)->count();
            }
            $rows[] = $row;
        }
        $totals = ['list' => 'TOTAL', 'leads' => $leads->count()];
        foreach ($buckets as $n => $label) {
            $totals['c'.$n] = $leads->filter(fn (array $l): bool => min($l['called'], 10) === $n)->count();
        }

        return [$this->section('Called counts by list', $columns, $rows, $totals)];
    }

    private function performanceComparison(int $org, CarbonImmutable $from, CarbonImmutable $to, array $users): array
    {
        $length = $to->diffInSeconds($from);
        $before = $from->subSeconds((int) $length);
        $now = $this->calls($org, $from, $to, $users)->groupBy('user_id');
        $then = $this->calls($org, $before, $from, $users)->groupBy('user_id');
        $rows = [];
        foreach ($users as $id => $name) {
            $a = $now->get($id, collect());
            $b = $then->get($id, collect());
            if ($a->isEmpty() && $b->isEmpty()) {
                continue;
            }
            $rows[] = ['agent' => $name, 'calls' => $a->count(), 'previous_calls' => $b->count(), 'calls_change' => $this->change($a->count(), $b->count()),
                'talk' => $this->hms((int) $a->sum('seconds')), 'previous_talk' => $this->hms((int) $b->sum('seconds')), 'talk_change' => $this->change((int) $a->sum('seconds'), (int) $b->sum('seconds'))];
        }

        return [$this->section('This period against the period before it ('.$before->format('Y-m-d').' to '.$from->subDay()->format('Y-m-d').')',
            [$this->column('agent', 'Agent'), $this->column('calls', 'Calls', 'number'), $this->column('previous_calls', 'Calls before', 'number'), $this->column('calls_change', 'Change %', 'number'),
                $this->column('talk', 'Talk time'), $this->column('previous_talk', 'Talk before'), $this->column('talk_change', 'Change %', 'number')], $rows)];
    }

    private function change(int|float $now, int|float $before): float|string
    {
        return $before > 0 ? round(100 * ($now - $before) / $before, 1) : ($now > 0 ? 'new' : 0);
    }

    /** Each agent's sign-in time by day: first sign-in, last sign-out, time signed in, calls and talk. */
    private function agentDays(int $org, CarbonImmutable $from, CarbonImmutable $to, array $users, bool $sheet): array
    {
        $tz = $from->getTimezone();
        $now = CarbonImmutable::now();
        $days = [];
        foreach ($this->sessions($from, $to, $users) as $s) {
            $end = $s['to'] ?? ($now < $to ? $now : $to);
            $day = $s['from']->setTimezone($tz)->format('Y-m-d');
            $d = &$days[$users[$s['user']] ?? '#'.$s['user']][$day];
            $d['first'] = isset($d['first']) ? min($d['first'], $s['from']) : $s['from'];
            $d['last'] = isset($d['last']) && $s['to'] === null ? $d['last'] : max($d['last'] ?? $end, $end);
            $d['seconds'] = ($d['seconds'] ?? 0) + max(0, $end->getTimestamp() - $s['from']->getTimestamp());
            $d['sessions'] = ($d['sessions'] ?? 0) + 1;
            unset($d);
        }
        $talk = [];
        foreach ($this->calls($org, $from, $to, $users) as $c) {
            $key = ($users[$c->user_id] ?? '#'.$c->user_id).'|'.$c->at->setTimezone($tz)->format('Y-m-d');
            $talk[$key] = ['calls' => ($talk[$key]['calls'] ?? 0) + 1, 'seconds' => ($talk[$key]['seconds'] ?? 0) + $c->seconds];
        }
        ksort($days);
        $rows = [];
        $total = 0;
        foreach ($days as $agent => $byDay) {
            ksort($byDay);
            foreach ($byDay as $day => $d) {
                $t = $talk[$agent.'|'.$day] ?? ['calls' => 0, 'seconds' => 0];
                $total += $d['seconds'];
                $row = ['agent' => $agent, 'day' => $day, 'first' => $d['first']->setTimezone($tz)->format('H:i:s'), 'last' => $d['last']->setTimezone($tz)->format('H:i:s'),
                    'logged' => $this->hms($d['seconds'])];
                $rows[] = $sheet ? $row + ['sessions' => $d['sessions']]
                    : $row + ['calls' => $t['calls'], 'talk' => $this->hms($t['seconds']), 'idle' => $this->hms(max(0, $d['seconds'] - $t['seconds']))];
            }
        }
        $base = [$this->column('agent', 'Agent'), $this->column('day', 'Day'), $this->column('first', 'First sign-in'), $this->column('last', 'Last sign-out'), $this->column('logged', 'Signed in')];

        return [$this->section($sheet ? 'Time sheet' : 'Time by agent and day', $sheet ? [...$base, $this->column('sessions', 'Sessions', 'number')]
            : [...$base, $this->column('calls', 'Calls', 'number'), $this->column('talk', 'Talk time'), $this->column('idle', 'Idle')], $rows,
            ['agent' => 'TOTAL', 'day' => '', 'first' => '', 'last' => '', 'logged' => $this->hms($total)])];
    }
}
