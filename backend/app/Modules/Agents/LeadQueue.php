<?php

declare(strict_types=1);

namespace App\Modules\Agents;

use App\Modules\CallTimes\CallTimeSchedule;
use App\Modules\Leads\LeadFilterController;
use App\Modules\Leads\LeadFilterMatcher;
use App\Modules\Campaigns\CampaignSettings;
use App\Modules\Identity\User;
use App\Modules\Leads\ListVicidial;
use Carbon\CarbonImmutable;
use App\Modules\Workspace\ConfigurationRecord;
use Illuminate\Support\Facades\DB;

/**
 * The order in which Active mode offers leads, following the agent's campaign as saved on the VICIdial screens (a
 * campaign that was never saved there keeps the plain oldest-first rehearsal order). It works on the contacts a rehearsal may
 * use (consent, suppression and list checks stay in SoftphoneAutoLead) and never places a call.
 *
 * - Dial Statuses decide which leads are dialable; a lead with no call yet is NEW, otherwise its status is the disposition
 *   of its latest call (an unsaved outcome counts as A answered, NA no answer, B declined).
 * - Lead Recycle makes a lead of another status dialable again after its attempt delay, up to its attempt maximum.
 * - Auto-Alt Dial dials a lead's alternate number (alt_phone, address3_phone) right after a call with one of its statuses.
 * - Call Count Limit and Daily Call Count Limit stop a lead after that many calls (0 is unlimited).
 * - Lead Order, Lead Order Secondary and List Mix order the rest.
 * The lead's calls are those saved by anyone to that number in the workspace.
 */
final class LeadQueue
{
    private const ANSWERED = ['A', 'AA'];
    private const CALL_LIMIT = 50000;

    public function __construct(private readonly SoftphoneAutoLead $pool, private readonly CampaignSettings $settings, private readonly CallTimeSchedule $callTimes) {}

    /** Whether this member's campaign drives the queue (otherwise the rehearsal's own order applies). */
    public function applies(User $user, int $organization): bool
    {
        return $this->settings->engine($user, $organization) !== null;
    }

    /** The lead after $afterId in queue order, or the head of the queue when $afterId is not in it (0, or it was just called). */
    public function next(User $user, int $organization, ?array $campaignIds, int $afterId): ?object
    {
        $queue = $this->queue($user, $organization, $campaignIds);
        $position = $afterId > 0 ? array_search($afterId, array_column($queue, 'id'), true) : false;
        $pick = $queue[$position === false ? 0 : $position + 1] ?? null;

        return $pick === null ? null : (object) ['id' => $pick['id'], 'number' => $pick['number']];
    }

    public function dialable(User $user, int $organization, ?array $campaignIds): int
    {
        return count($this->queue($user, $organization, $campaignIds));
    }

    /** @return list<array{id: int, number: string, status: string}> */
    public function queue(User $user, int $organization, ?array $campaignIds): array
    {
        // A validator is never given a lead from the list.
        if (Validators::is($organization, (int) $user->getKey())) {
            return [];
        }
        $engine = $this->settings->engine($user, $organization);
        if ($engine === null) {
            return [];
        }
        $s = $engine['settings'];
        $now = CarbonImmutable::now();
        $pool = $this->pool->pool($organization, $campaignIds);
        if ($pool->isEmpty()) {
            return [];
        }
        $records = DB::table('lead_records')->whereIn('id', $pool->pluck('id')->all())->get(['id', 'list_id', 'attributes'])->keyBy('id');
        $events = $this->history($organization);
        $resets = $this->resets($organization);
        $expired = $this->expiredLists($organization, $now);
        $dayStart = $now->startOfDay();

        $dial = $this->dialStatuses($s['dial_statuses']);
        $recycle = [];
        foreach ($engine['tables']['recycle'] ?? [] as $row) {
            if (($row['active'] ?? 'N') === 'Y') {
                $recycle[strtoupper((string) $row['status'])] = ['delay' => (int) $row['attempt_delay'], 'max' => (int) $row['attempt_maximum']];
            }
        }
        $altStatuses = array_map(fn (array $r): string => strtoupper((string) $r['status']), $engine['tables']['auto_alt'] ?? []);
        $callLimit = (int) $s['call_count_limit'];
        $dailyLimit = (int) $s['daily_call_count_limit'];

        // The campaign's Lead Filter: only leads that satisfy its Filter SQL (or, an older filter, every condition) are dialed.
        $condition = LeadFilterController::conditionFor($organization, $s['lead_filter_id']);
        $filter = $condition === null || $condition['sql'] !== null ? null : $condition['rules'];
        $passing = $condition === null || $condition['sql'] === null ? null
            : DB::table('lead_records as r')->whereIn('r.id', $records->keys()->all() ?: [0])->whereRaw($condition['sql'])->pluck('r.id')->flip()->all();
        // The campaign's Local Call Time: a lead is dialed only while its own local time is inside the call time (its state call time, a holiday).
        $zone = CallTimeSchedule::organizationZone($organization);
        $dnc = \App\Modules\Compliance\DncNumbers::all($organization) + \App\Modules\Compliance\DncNumbers::blacklisted($organization) + \App\Modules\Compliance\DncNumbers::forCampaign($organization, $engine['campaign_id'], $s);   // internal list, the blacklisted numbers and the campaign DNC lists
        $callTime = $s['local_call_time'];

        $leads = [];
        foreach ($pool as $row) {
            $record = $records->get($row->id);
            if ($record === null) {
                continue;
            }
            if (isset($expired[(int) $record->list_id])) {
                continue;   // the list's Expiration Date has passed
            }
            $attributes = json_decode((string) $record->attributes, true) ?: [];
            if (($filter !== null && ! LeadFilterMatcher::matches($attributes, $filter)) || ($passing !== null && ! isset($passing[(int) $record->id]))) {
                continue;
            }
            if (! $this->callTimes->open($organization, $callTime, $attributes['state'] ?? null, $now->utc(), $zone)) {
                continue;
            }
            $main = $this->digits((string) $row->number);
            if (isset($dnc[$main])) {
                continue;   // on the internal DNC list
            }
            $numbers = array_values(array_unique(array_filter([$main, ...$this->alternates($s['auto_alt_dial'], $attributes)])));
            // The lead's state: calls to any of its numbers since its list's last "reset called status"; the latest one decides its status.
            $cutoff = $resets[(int) $record->list_id] ?? null;
            $calls = 0;
            $last = null;
            $lastStatus = null;
            $todayCalls = 0;
            $byStatus = [];
            $tried = [];
            foreach ($numbers as $number) {
                foreach ($events[$number] ?? [] as [$at, $eventStatus]) {
                    if ($cutoff !== null && $at < $cutoff) {
                        continue;
                    }
                    $calls++;
                    $tried[$number] = true;
                    if ($number === $main) {
                        $byStatus[$eventStatus] = ($byStatus[$eventStatus] ?? 0) + 1;
                    }
                    if ($at >= $dayStart->toDateTimeString()) {
                        $todayCalls++;
                    }
                    if ($last === null || $at >= $last) {
                        $last = $at;
                        $lastStatus = $eventStatus;
                    }
                }
            }
            $status = $lastStatus ?? 'NEW';
            if (($callLimit > 0 && $calls >= $callLimit) || ($dailyLimit > 0 && $todayCalls >= $dailyLimit)) {
                continue;
            }
            $number = $row->number;
            $viaAlt = false;
            if ($lastStatus !== null && in_array($status, $altStatuses, true)) {
                foreach (array_slice($numbers, 1) as $alternate) {
                    if (! isset($tried[$alternate])) {
                        $number = $alternate;   // an alternate number not tried yet is dialed before the lead is tried again
                        $viaAlt = true;
                        break;
                    }
                }
            }
            if (! $viaAlt) {
                $recycled = isset($recycle[$status]) && ! in_array($status, $dial, true) && $last !== null
                    && $now->diffInSeconds($last, false) * -1 >= $recycle[$status]['delay'] && ($byStatus[$status] ?? 0) <= $recycle[$status]['max'];
                if (! in_array($status, $dial, true) && ! $recycled) {
                    continue;
                }
            }
            $leads[] = ['id' => (int) $row->id, 'number' => (string) $number, 'status' => $status, 'list_id' => (int) $record->list_id, 'calls' => $calls,
                'last_at' => $last, 'attributes' => $attributes, 'digits' => $main];
        }

        return $this->mix($this->order($leads, $s, $user, $now), $s, $engine['tables']['list_mix'] ?? []);
    }

    /**
     * Every outbound rehearsal call of the workspace by the number it dialed, oldest first.
     *
     * @return array<string, list<array{0: string, 1: string}>> digits => [[started at, status], ...]
     */
    private function history(int $organization): array
    {
        $rows = DB::table('softphone_calls')->where('organization_id', $organization)->where('direction', 'outbound')->orderBy('started_at')->limit(self::CALL_LIMIT)
            ->get(['number', 'outcome', 'disposition', 'disposition_snapshot', 'started_at']);
        $events = [];
        foreach ($rows as $call) {
            $snapshot = json_decode((string) $call->disposition_snapshot, true) ?: [];
            $status = strtoupper((string) ($snapshot['code'] ?? $call->disposition ?? match ((string) $call->outcome) { 'completed' => 'A', 'cancelled' => 'NA', 'declined' => 'B', default => $call->outcome }));
            $events[$this->digits((string) $call->number)][] = [CarbonImmutable::parse($call->started_at)->toDateTimeString(), $status];
        }

        return $events;
    }

    /** @return array<int, true> the lists whose Expiration Date (YYYY-MM-DD) is before today: their leads are no longer dialed */
    private function expiredLists(int $organization, CarbonImmutable $now): array
    {
        $out = [];
        foreach (ConfigurationRecord::where('organization_id', $organization)->where('kind', 'list-vicidial')->get(['name', 'fields']) as $record) {
            $date = trim((string) ($record->fields['expiration_date'] ?? ''));
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/D', $date) === 1 && $date < $now->toDateString()) {
                $out[(int) $record->name] = true;
            }
        }

        return $out;
    }

    /** @return array<int, string> list id => when its called statuses were last reset (manually or by its Reset Times) */
    private function resets(int $organization): array
    {
        $out = [];
        foreach (ConfigurationRecord::where('organization_id', $organization)->where('kind', 'list-vicidial')->get(['name', 'fields']) as $record) {
            $cutoff = ListVicidial::resetCutoff($record->fields ?? []);
            if ($cutoff !== null) {
                $out[(int) $record->name] = $cutoff->toDateTimeString();
            }
        }

        return $out;
    }

    /** @return list<string> the statuses of "Dial Statuses" (a trailing "-" ends the list); NEW when none are set */
    private function dialStatuses(string $text): array
    {
        $statuses = [];
        foreach (preg_split('/\s+/', trim($text)) ?: [] as $token) {
            if ($token === '-') {
                break;
            }
            if ($token !== '') {
                $statuses[] = strtoupper($token);
            }
        }

        return $statuses === [] ? ['NEW'] : $statuses;
    }

    /** @return list<string> the alternate numbers Auto Alt-Number Dialing allows, in order */
    private function alternates(string $mode, array $attributes): array
    {
        $out = [];
        if (in_array($mode, ['ALT_ONLY', 'ALT_AND_ADDR3', 'ALT_AND_EXTENDED', 'ALT_AND_ADDR3_AND_EXTENDED'], true)) {
            $out[] = $this->digits((string) ($attributes['alt_phone'] ?? ''));
        }
        if (in_array($mode, ['ADDR3_ONLY', 'ALT_AND_ADDR3', 'ALT_AND_ADDR3_AND_EXTENDED'], true)) {
            $out[] = $this->digits((string) ($attributes['address3_phone'] ?? ''));
        }

        return array_values(array_filter($out, fn (string $n): bool => $n !== ''));
    }

    /** Digits only, a ten-digit number written the way the lead pool writes it (with the leading 1). */
    private function digits(string $number): string
    {
        $digits = preg_replace('/\D/', '', $number) ?? '';
        $digits = strlen($digits) === 10 ? '1'.$digits : $digits;

        return preg_match('/^[0-9]{7,15}$/D', $digits) === 1 ? $digits : '';
    }

    /** @param list<array<string, mixed>> $leads @return list<array<string, mixed>> */
    private function order(array $leads, array $s, User $user, CarbonImmutable $now): array
    {
        $salt = $user->id.$now->toDateString();
        $primary = strtoupper(trim($s['lead_order']));
        $secondary = strtoupper(trim($s['lead_order_secondary']));
        $key = function (array $lead, string $by) use ($salt): string|int|float {
            return match (true) {
                str_contains($by, 'PHONE') => $lead['digits'],
                str_contains($by, 'LAST NAME') => mb_strtolower((string) ($lead['attributes']['last_name'] ?? '')),
                str_contains($by, 'COUNT') => $lead['calls'],
                str_contains($by, 'LAST CALL TIME'), str_contains($by, 'CALLTIME') => (string) $lead['last_at'],
                str_contains($by, 'RANK') => (float) ($lead['attributes']['rank'] ?? 0),
                str_contains($by, 'OWNER') => mb_strtolower((string) ($lead['attributes']['owner'] ?? '')),
                str_contains($by, 'TIMEZONE') => (string) ($lead['attributes']['timezone'] ?? ''),
                str_contains($by, 'VENDOR') => (string) ($lead['attributes']['vendor_lead_code'] ?? ''),
                $by === 'RANDOM' => md5($lead['id'].$salt),
                default => $lead['id'],
            };
        };
        $desc = fn (string $by): bool => str_starts_with($by, 'UP') || str_ends_with($by, 'DESCEND');
        $random = ($s['lead_order_randomize'] ?? 'N') === 'Y';
        usort($leads, function (array $a, array $b) use ($key, $primary, $secondary, $desc, $random, $salt): int {
            $cmp = $key($a, $primary) <=> $key($b, $primary);
            if ($cmp !== 0) {
                return $desc($primary) ? -$cmp : $cmp;
            }
            // List Order Randomize replaces the by-lead-id tie-break; a call time or vendor tie-break still applies.
            $cmp = $random && str_starts_with($secondary, 'LEAD_') ? 0 : $key($a, $secondary) <=> $key($b, $secondary);
            if ($cmp !== 0) {
                return $desc($secondary) ? -$cmp : $cmp;
            }

            // List Order Randomize: leads that tie on the order are taken in a random (per agent, per day) order instead of by id.
            return $random ? md5($a['id'].$salt) <=> md5($b['id'].$salt) : $a['id'] <=> $b['id'];
        });

        return $leads;
    }

    /**
     * List Mix: with a mix chosen on the campaign (and ACTIVE) only the lists of the mix are used, each list limited to its
     * own statuses, and the leads of those lists are taken EVEN_MIX (round robin by each list's percent), IN_ORDER (list by
     * list) or RANDOM.
     *
     * @param list<array<string, mixed>> $leads @param list<array<string, string>> $mixes
     * @return list<array{id: int, number: string, status: string}>
     */
    private function mix(array $leads, array $s, array $mixes): array
    {
        $plain = fn (array $list): array => array_map(fn (array $l): array => ['id' => $l['id'], 'number' => $l['number'], 'status' => $l['status']], $list);
        $chosen = strtoupper(trim($s['list_order_mix']));
        $mix = null;
        foreach ($mixes as $row) {
            if (strtoupper((string) $row['vcl_id']) === $chosen && ($row['status'] ?? '') === 'ACTIVE') {
                $mix = $row;
            }
        }
        if ($mix === null) {
            return $plain($leads);
        }
        $lists = [];
        foreach (preg_split('/\R/', (string) ($mix['list_mix_container'] ?? '')) ?: [] as $line) {
            $part = array_map('trim', explode('|', $line));
            if (preg_match('/^[1-9][0-9]*$/D', $part[0] ?? '') === 1) {
                $allowed = array_values(array_filter(preg_split('/\s+/', strtoupper((string) ($part[3] ?? ''))) ?: [], fn (string $t): bool => $t !== '' && $t !== '-'));
                $lists[(int) $part[0]] = ['weight' => max(1, (int) ($part[2] ?? 1)), 'allowed' => $allowed, 'leads' => []];
            }
        }
        foreach ($leads as $lead) {
            if (isset($lists[$lead['list_id']]) && ($lists[$lead['list_id']]['allowed'] === [] || in_array($lead['status'], $lists[$lead['list_id']]['allowed'], true))) {
                $lists[$lead['list_id']]['leads'][] = $lead;
            }
        }
        $method = (string) ($mix['mix_method'] ?? 'EVEN_MIX');
        $out = [];
        if ($method === 'IN_ORDER') {
            foreach ($lists as $list) {
                array_push($out, ...$list['leads']);
            }
        } else {
            $taken = array_fill_keys(array_keys($lists), 0);
            while (array_sum(array_map(fn (array $l): int => count($l['leads']), $lists)) > 0) {
                // The list furthest behind its share goes next (equal shares round robin).
                $pickId = null;
                $best = INF;
                foreach ($lists as $id => $list) {
                    if ($list['leads'] !== [] && $taken[$id] / $list['weight'] < $best) {
                        $best = $taken[$id] / $list['weight'];
                        $pickId = $id;
                    }
                }
                $out[] = array_shift($lists[$pickId]['leads']);
                $taken[$pickId]++;
            }
            if ($method === 'RANDOM') {
                usort($out, fn (array $a, array $b): int => md5((string) $a['id']) <=> md5((string) $b['id']));
            }
        }

        return $plain($out);
    }
}
