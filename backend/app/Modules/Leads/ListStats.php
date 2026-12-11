<?php

declare(strict_types=1);

namespace App\Modules\Leads;

use App\Modules\Campaigns\CampaignSettings;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * The lists tables VICIdial shows under a list: statuses within the list, owners, ranks and called counts. A lead's status
 * is the status of its latest rehearsal call since the list's last "reset called status"; a lead never called is NEW.
 */
final class ListStats
{
    private const NAMES = [
        'NEW' => 'New Lead', 'A' => 'Answering Machine', 'AA' => 'Answering Machine Auto', 'B' => 'Busy', 'CALLBK' => 'Call Back', 'DC' => 'Disconnected Number',
        'DEC' => 'Declined Sale', 'DNC' => 'DO NOT CALL', 'DROP' => 'Agent Not Available', 'N' => 'No Answer', 'NA' => 'No Answer AutoDial', 'NI' => 'Not Interested',
        'SALE' => 'Sale Made', 'XFER' => 'Call Transferred', 'PU' => 'Call Picked Up', 'PM' => 'Played Message', 'ERI' => 'Agent Error', 'DAIR' => 'Dead Air',
        'HUAP' => 'Hung Up After Pitch', 'HUBP' => 'Hung Up Before Pitch', 'LRERR' => 'Lead Record Error',
    ];
    private const CALL_LIMIT = 100000;

    public function __construct(private readonly CampaignSettings $campaigns) {}

    public function read(int $organization, int $list, ?int $campaign): array
    {
        $record = ListVicidial::record($organization, $list);
        $cutoff = ($record === null ? null : ListVicidial::resetCutoff($record->fields ?? []))?->toDateTimeString();
        $leads = DB::table('lead_records')->where('organization_id', $organization)->where('list_id', $list)->whereNull('deleted_at')
            ->get(['id', 'attributes']);
        $calls = $this->calls($organization);
        $names = $this->campaigns->statusNames($organization, $campaign);
        $names += self::NAMES;
        $dialable = $campaign === null ? ['NEW'] : $this->campaigns->dialStatuses($organization, $campaign);

        $perStatus = [];
        $owners = [];
        $ranks = [];
        $zones = [];
        $fallback = \App\Modules\CallTimes\CallTimeSchedule::organizationZone($organization);
        $counted = [];
        $maxCalls = 0;
        foreach ($leads as $lead) {
            $attributes = json_decode((string) $lead->attributes, true) ?: [];
            $digits = $this->digits((string) ($attributes['phone_number'] ?? ''));
            $events = array_values(array_filter($calls[$digits] ?? [], fn (array $e): bool => $cutoff === null || $e[0] >= $cutoff));
            $status = $events === [] ? 'NEW' : strtoupper((string) end($events)[1]);
            $called = $events !== [];
            $perStatus[$status][$called ? 'called' : 'not_called'] = ($perStatus[$status][$called ? 'called' : 'not_called'] ?? 0) + 1;
            $owner = (string) ($attributes['owner'] ?? '');
            $rank = (string) ($attributes['rank'] ?? '0');
            $owners[$owner][$called ? 'called' : 'not_called'] = ($owners[$owner][$called ? 'called' : 'not_called'] ?? 0) + 1;
            $ranks[$rank][$called ? 'called' : 'not_called'] = ($ranks[$rank][$called ? 'called' : 'not_called'] ?? 0) + 1;
            $zone = \App\Modules\CallTimes\CallTimeSchedule::zone($attributes['state'] ?? null, $fallback);
            $zones[$zone][$called ? 'called' : 'not_called'] = ($zones[$zone][$called ? 'called' : 'not_called'] ?? 0) + 1;
            if ($called) {
                $counted[$status][count($events)] = ($counted[$status][count($events)] ?? 0) + 1;
                $maxCalls = max($maxCalls, count($events));
            }
        }
        ksort($perStatus);
        $statuses = [];
        foreach ($perStatus as $status => $row) {
            $called = $row['called'] ?? 0;
            $not = $row['not_called'] ?? 0;
            $statuses[] = ['status' => $status, 'name' => $names[$status] ?? '', 'called' => $called, 'not_called' => $not,
                'dialable' => in_array($status, $dialable, true) ? $not : 0, 'penetration' => $called + $not > 0 ? round(100 * $called / ($called + $not)) : 0];
        }
        $split = fn (array $groups, string $key): array => array_map(fn ($name, $row): array => [$key => (string) $name, 'called' => $row['called'] ?? 0, 'not_called' => $row['not_called'] ?? 0],
            array_keys($groups), array_values($groups));
        // Time zones within the list: the lead's state decides its zone (the workspace's zone when it has none); shown as the GMT offset now.
        $now = CarbonImmutable::now();
        $timeZones = [];
        foreach ($zones as $zone => $row) {
            $hours = (new \DateTimeZone($zone))->getOffset($now) / 3600;
            $timeZones[] = ['zone' => $zone, 'gmt' => number_format($hours, 2, '.', ''), 'called' => $row['called'] ?? 0, 'not_called' => $row['not_called'] ?? 0];
        }
        usort($timeZones, fn (array $a, array $b): int => (float) $a['gmt'] <=> (float) $b['gmt'] ?: strcmp($a['zone'], $b['zone']));
        ksort($owners);
        ksort($ranks);
        $matrix = [];
        foreach ($counted as $status => $byCount) {
            $row = ['status' => $status, 'name' => $names[$status] ?? '', 'counts' => [], 'subtotal' => array_sum($byCount)];
            for ($n = 1; $n <= $maxCalls; $n++) {
                $row['counts'][] = $byCount[$n] ?? 0;
            }
            $matrix[] = $row;
        }
        usort($matrix, fn (array $a, array $b): int => strcmp($a['status'], $b['status']));

        return [
            'list_id' => $list, 'total' => $leads->count(), 'reset_at' => ($record === null ? null : ListVicidial::resetCutoff($record->fields ?? []))?->toIso8601String(),
            'statuses' => $statuses,
            'owners' => $split($owners, 'owner'), 'ranks' => $split($ranks, 'rank'), 'time_zones' => $timeZones,
            'called_counts' => ['max' => $maxCalls, 'rows' => $matrix],
        ];
    }

    /** @return array<string, list<array{0:string,1:string}>> digits => [[started at, status]] oldest first */
    private function calls(int $organization): array
    {
        $out = [];
        $rows = DB::table('softphone_calls')->where('organization_id', $organization)->where('direction', 'outbound')->orderBy('started_at')->limit(self::CALL_LIMIT)
            ->get(['number', 'outcome', 'disposition', 'disposition_snapshot', 'started_at']);
        foreach ($rows as $call) {
            $snapshot = json_decode((string) $call->disposition_snapshot, true) ?: [];
            $status = strtoupper((string) ($snapshot['code'] ?? $call->disposition ?? match ((string) $call->outcome) { 'completed' => 'A', 'cancelled' => 'NA', 'declined' => 'B', default => $call->outcome }));
            $out[$this->digits((string) $call->number)][] = [CarbonImmutable::parse($call->started_at)->toDateTimeString(), $status];
        }

        return $out;
    }

    private function digits(string $number): string
    {
        $digits = preg_replace('/\D/', '', $number) ?? '';

        return strlen($digits) === 10 ? '1'.$digits : $digits;
    }
}
