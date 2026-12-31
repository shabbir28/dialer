<?php

declare(strict_types=1);

namespace App\Modules\Leads;

use App\Modules\Campaigns\CampaignSettings;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * The lists tables VICIdial shows under a list: statuses within the list, owners, ranks, time zones and called counts. A lead's status
 * is its dial status (VICIdial's vicidial_list.status, kept by the dialer and the agents' dispositions); it counts as called when it was
 * called since the list's last "reset called status" (VICIdial's called_since_last_reset), and its called count is how often it was dialed.
 * Everything is counted in the database, so a list of lakhs of leads opens at once.
 */
final class ListStats
{
    private const NAMES = [
        'NEW' => 'New Lead', 'A' => 'Answering Machine', 'AA' => 'Answering Machine Auto', 'B' => 'Busy', 'CALLBK' => 'Call Back', 'DC' => 'Disconnected Number',
        'DEC' => 'Declined Sale', 'DNC' => 'DO NOT CALL', 'DROP' => 'Agent Not Available', 'N' => 'No Answer', 'NA' => 'No Answer AutoDial', 'NI' => 'Not Interested',
        'SALE' => 'Sale Made', 'XFER' => 'Call Transferred', 'PU' => 'Call Picked Up', 'PM' => 'Played Message', 'ERI' => 'Agent Error', 'DAIR' => 'Dead Air',
        'HUAP' => 'Hung Up After Pitch', 'HUBP' => 'Hung Up Before Pitch', 'LRERR' => 'Lead Record Error',
    ];

    public function __construct(private readonly CampaignSettings $campaigns) {}

    public function read(int $organization, int $list, ?int $campaign): array
    {
        $record = ListVicidial::record($organization, $list);
        $cutoff = $record === null ? null : ListVicidial::resetCutoff($record->fields ?? []);
        // Called since the last reset (never reset: called at all).
        $calledSql = $cutoff === null ? 'r.last_called_at is not null' : 'r.last_called_at is not null and r.last_called_at >= ?';
        $calledBind = $cutoff === null ? [] : [$cutoff->utc()->toIso8601String()];
        $statusSql = "coalesce(nullif(r.dial_status, ''), 'NEW')";
        $base = fn () => DB::table('lead_records as r')->where('r.organization_id', $organization)->where('r.list_id', $list)->whereNull('r.deleted_at');
        $split = fn (string $key) => $base()->selectRaw($key.' as k, count(*) filter (where '.$calledSql.') as called, count(*) filter (where not ('.$calledSql.')) as not_called',
            [...$calledBind, ...$calledBind])->groupByRaw('1')->get();

        $names = $this->campaigns->statusNames($organization, $campaign) + self::NAMES;
        $dialable = $campaign === null ? ['NEW'] : $this->campaigns->dialStatuses($organization, $campaign);
        $total = 0;
        $statuses = [];
        foreach ($split($statusSql)->sortBy('k') as $row) {
            $called = (int) $row->called;
            $not = (int) $row->not_called;
            $total += $called + $not;
            $statuses[] = ['status' => (string) $row->k, 'name' => $names[$row->k] ?? '', 'called' => $called, 'not_called' => $not,
                'dialable' => in_array($row->k, $dialable, true) ? $not : 0, 'penetration' => $called + $not > 0 ? round(100 * $called / ($called + $not)) : 0];
        }
        $groups = fn (string $key, string $name) => $split("coalesce(r.attributes->>'".$key."', '')")->sortBy('k')
            ->map(fn ($row): array => [$name => (string) $row->k, 'called' => (int) $row->called, 'not_called' => (int) $row->not_called])->values()->all();
        $owners = $groups('owner', 'owner');
        $ranks = array_map(fn (array $r): array => ['rank' => $r['rank'] === '' ? '0' : $r['rank']] + $r, $groups('rank', 'rank'));

        // Time zones within the list: the lead's state decides its zone (the workspace's zone when it has none); shown as the GMT offset now.
        $fallback = \App\Modules\CallTimes\CallTimeSchedule::organizationZone($organization);
        $zones = [];
        foreach ($split("coalesce(r.attributes->>'state', '')") as $row) {
            $zone = \App\Modules\CallTimes\CallTimeSchedule::zone($row->k === '' ? null : (string) $row->k, $fallback);
            $zones[$zone]['called'] = ($zones[$zone]['called'] ?? 0) + (int) $row->called;
            $zones[$zone]['not_called'] = ($zones[$zone]['not_called'] ?? 0) + (int) $row->not_called;
        }
        $now = CarbonImmutable::now();
        $timeZones = [];
        foreach ($zones as $zone => $row) {
            $hours = (new \DateTimeZone($zone))->getOffset($now) / 3600;
            $timeZones[] = ['zone' => $zone, 'gmt' => number_format($hours, 2, '.', ''), 'called' => $row['called'], 'not_called' => $row['not_called']];
        }
        usort($timeZones, fn (array $a, array $b): int => (float) $a['gmt'] <=> (float) $b['gmt'] ?: strcmp($a['zone'], $b['zone']));

        // Called counts: the leads called since the reset, by status and by how many times they were dialed.
        $counted = $base()->whereRaw($calledSql, $calledBind)->selectRaw($statusSql.' as s, greatest(r.called_count, 1) as n, count(*) as leads')->groupByRaw('1, 2')->get();
        $maxCalls = (int) ($counted->max('n') ?? 0);
        $matrix = [];
        foreach ($counted->groupBy('s') as $status => $rows) {
            $row = ['status' => (string) $status, 'name' => $names[$status] ?? '', 'counts' => array_fill(0, $maxCalls, 0), 'subtotal' => 0];
            foreach ($rows as $r) {
                $row['counts'][(int) $r->n - 1] = (int) $r->leads;
                $row['subtotal'] += (int) $r->leads;
            }
            $matrix[] = $row;
        }
        usort($matrix, fn (array $a, array $b): int => strcmp($a['status'], $b['status']));

        return [
            'list_id' => $list, 'total' => $total, 'reset_at' => $cutoff?->toIso8601String(),
            'statuses' => $statuses, 'owners' => $owners, 'ranks' => $ranks, 'time_zones' => $timeZones,
            'called_counts' => ['max' => $maxCalls, 'rows' => $matrix],
        ];
    }
}
