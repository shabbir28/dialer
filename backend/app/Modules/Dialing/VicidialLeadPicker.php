<?php

declare(strict_types=1);

namespace App\Modules\Dialing;

use App\Modules\CallTimes\CallTimeSchedule;
use App\Modules\Campaigns\CampaignSettings;
use App\Modules\Leads\LeadFilterController;
use App\Modules\Leads\LeadFilterMatcher;
use App\Modules\Leads\ListVicidial;
use App\Modules\Workspace\ConfigurationRecord;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;

/**
 * The leads the auto dialer may call next for a campaign that follows VICIdial rules, in the order VICIdial's hopper would load them:
 *
 * - Dial Statuses: a lead whose status is one of them, and that was not called since its list's last reset ("Reset Lead-Called-Status").
 * - Lead Recycle: a lead with a recycled status is called again after its attempt delay, up to its attempt maximum since the reset.
 * - Call Count Limit and Daily Call Count Limit (0 is no limit), the list's Expiration Date, the Lead Filter and the Local Call Time.
 * - List Order and List Order Secondary set the order. (The "2nd NEW" kinds keep their base order; List Mix is not used here.)
 */
final class VicidialLeadPicker
{
    /** A lead is never called twice within this many seconds, whatever its recycle delay. */
    private const MIN_GAP_SECONDS = 120;
    /** A lead the compliance check refused (closed hours, Do Not Call) is looked at again after this long. */
    private const REFUSED_PAUSE_MINUTES = 15;

    public function __construct(private readonly CampaignSettings $settings, private readonly CallTimeSchedule $callTimes) {}

    /**
     * @param Builder $query the campaign's leads (lead_records as r): its lists, numbers that can be dialed, its states
     * @param list<int> $lists
     * @return Collection<int, object{id: int, attributes: string}>
     */
    public function candidates(int $organization, int $campaign, array $lists, Builder $query, int $limit, ?CarbonImmutable $now = null): Collection
    {
        $now ??= CarbonImmutable::now();
        $prepared = $this->eligible($organization, $campaign, $lists, $query, $now);
        if ($prepared === null) {
            return collect();
        }
        [$s, $condition, $live, $listTimes] = $prepared;
        $random = $this->order($query, (string) $s['lead_order'], (string) $s['lead_order_secondary']);
        $take = max($limit * 4, 40);
        $rows = collect();
        if ($random) {
            // Random order: the list is entered at a random place and worked from there (sorting lakhs of leads at random is slow),
            // and from the top when nothing is left after that place.
            $span = \Illuminate\Support\Facades\DB::table('lead_records')->where('organization_id', $organization)->whereIn('list_id', $live)->selectRaw('min(id) as low, max(id) as high')->first();
            if ($span !== null && $span->low !== null) {
                $rows = (clone $query)->where('r.id', '>=', random_int((int) $span->low, (int) $span->high))->orderBy('r.id')->limit($take)->get(['r.id', 'r.list_id', 'r.attributes']);
            }
            if ($rows->isEmpty()) {
                $rows = $query->orderBy('r.id')->limit($take)->get(['r.id', 'r.list_id', 'r.attributes']);
            }
        } else {
            $rows = $query->limit($take)->get(['r.id', 'r.list_id', 'r.attributes']);
        }

        return $this->open($organization, $s, $condition, $rows, $now, $limit, $listTimes);
    }

    /**
     * Of the given leads (in the hopper), those that still qualify now, in the given order: a lead whose status, list, filter or
     * calling hours changed since it was loaded is left out.
     *
     * @param list<int> $ids
     * @return Collection<int, object{id: int, attributes: string}>
     */
    public function stillEligible(int $organization, int $campaign, array $lists, Builder $query, array $ids, ?CarbonImmutable $now = null): Collection
    {
        $now ??= CarbonImmutable::now();
        $prepared = $ids === [] ? null : $this->eligible($organization, $campaign, $lists, $query->whereIn('r.id', $ids), $now);
        if ($prepared === null) {
            return collect();
        }
        [$s, $condition, , $listTimes] = $prepared;
        $rows = $query->get(['r.id', 'r.list_id', 'r.attributes'])->keyBy('id');
        $ordered = collect($ids)->map(fn (int $id) => $rows->get($id))->filter()->values();

        return $this->open($organization, $s, $condition, $ordered, $now, count($ids), $listTimes);
    }

    /**
     * Narrows the campaign's leads to those VICIdial's hopper would load: Dial Statuses, Lead Recycle, call limits, list expiry and
     * the Lead Filter's SQL. Null when none of the lists can be dialed.
     *
     * @param list<int> $lists
     * @return array{0: array<string, string>, 1: array<string, mixed>|null, 2: list<int>, 3: array<int, string>}|null
     */
    private function eligible(int $organization, int $campaign, array $lists, Builder $query, CarbonImmutable $now): ?array
    {
        $engine = $this->settings->campaignEngine($organization, $campaign);
        $s = $engine['settings'];
        $dial = self::statuses((string) $s['dial_statuses']);

        // The lists' own VICIdial settings: when their called statuses were last reset, and whether they have expired.
        $cutoffs = [];
        $live = [];
        $listTimes = [];
        $records = ConfigurationRecord::where('organization_id', $organization)->where('kind', 'list-vicidial')->whereIn('name', array_map('strval', $lists))->get(['name', 'fields'])->keyBy('name');
        foreach ($lists as $list) {
            $fields = $records->get((string) $list)?->fields ?? [];
            $expires = trim((string) ($fields['expiration_date'] ?? ''));
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/D', $expires) === 1 && $expires < $now->toDateString()) {
                continue;
            }
            $live[] = $list;
            // The list's own Local Call Time overrides the campaign's for its leads ("campaign": use the campaign's).
            $own = trim((string) ($fields['local_call_time'] ?? ''));
            if ($own !== '' && strtolower($own) !== 'campaign') {
                $listTimes[$list] = $own;
            }
            $cutoff = ListVicidial::resetCutoff($fields, $now);
            if ($cutoff !== null) {
                $cutoffs[$list] = $cutoff->utc()->toIso8601String();
            }
        }
        if ($live === []) {
            return null;
        }
        // When the lead's list was last reset (never: the beginning of time).
        $cut = "'-infinity'::timestamptz";
        $cutBindings = [];
        if ($cutoffs !== []) {
            $cut = 'case r.list_id';
            foreach ($cutoffs as $list => $at) {
                $cut .= ' when ? then ?::timestamptz';
                array_push($cutBindings, $list, $at);
            }
            $cut .= " else '-infinity'::timestamptz end";
        }

        $recycle = [];
        foreach ($engine['tables']['recycle'] ?? [] as $row) {
            $status = LeadDialState::code((string) ($row['status'] ?? ''));
            if (($row['active'] ?? 'N') === 'Y' && $status !== '' && ! in_array($status, $dial, true)) {
                $recycle[$status] = ['delay' => max(self::MIN_GAP_SECONDS, (int) ($row['attempt_delay'] ?? 1800)), 'max' => max(1, (int) ($row['attempt_maximum'] ?? 2))];
            }
        }

        $query->whereIn('r.list_id', $live)
            ->where(function (Builder $eligible) use ($dial, $cut, $cutBindings, $recycle): void {
                // A dial status, not called since the list was reset.
                $eligible->where(fn (Builder $q) => $q->whereIn('r.dial_status', $dial)
                    ->where(fn (Builder $c) => $c->whereNull('r.last_called_at')->orWhereRaw('r.last_called_at < '.$cut, $cutBindings)));
                // A recycled status, once its delay has passed and while it has attempts left.
                foreach ($recycle as $status => $rule) {
                    $eligible->orWhere(fn (Builder $q) => $q->where('r.dial_status', $status)
                        ->whereRaw("r.last_called_at <= now() - (? * interval '1 second')", [$rule['delay']])
                        ->whereRaw("(select count(*) from auto_dial_attempts a where a.lead_record_id = r.id and a.outcome <> 'refused' and a.created_at > ".$cut.') <= ?',
                            [...$cutBindings, $rule['max']]));
                }
            })
            ->whereNotExists(fn ($a) => $a->selectRaw('1')->from('auto_dial_attempts as a')->whereColumn('a.lead_record_id', 'r.id')
                ->where('a.created_at', '>', $now->subSeconds(self::MIN_GAP_SECONDS)))
            ->whereNotExists(fn ($a) => $a->selectRaw('1')->from('auto_dial_attempts as a')->whereColumn('a.lead_record_id', 'r.id')->where('a.outcome', 'refused')
                ->where('a.created_at', '>', $now->subMinutes(self::REFUSED_PAUSE_MINUTES)));
        if (($limitAll = (int) $s['call_count_limit']) > 0) {
            $query->where('r.called_count', '<', $limitAll);
        }
        if (($limitDay = (int) $s['daily_call_count_limit']) > 0) {
            $query->whereRaw("(select count(*) from auto_dial_attempts a where a.lead_record_id = r.id and a.outcome <> 'refused' and a.created_at >= ?) < ?",
                [$now->startOfDay()->utc()->toIso8601String(), $limitDay]);
        }
        // The Lead Filter's Filter SQL is part of the query, as VICIdial's hopper adds it; an older condition-list filter is checked below.
        $condition = LeadFilterController::conditionFor($organization, (string) $s['lead_filter_id']);
        if ($condition !== null && $condition['sql'] !== null) {
            $query->whereRaw($condition['sql']);
        }

        return [$s, $condition, $live, $listTimes];
    }

    /**
     * The leads among $rows that an older condition-list Lead Filter and the Local Call Time (the list's own, else the campaign's) allow
     * now, at most $limit.
     *
     * @param array<string, string> $s
     * @param array<string, mixed>|null $condition
     * @param Collection<int, object> $rows
     * @return Collection<int, object{id: int, attributes: string}>
     */
    private function open(int $organization, array $s, ?array $condition, Collection $rows, CarbonImmutable $now, int $limit, array $listTimes = []): Collection
    {
        $filter = $condition === null || $condition['sql'] !== null ? null : $condition['rules'];
        $callTime = (string) $s['local_call_time'];
        $zone = CallTimeSchedule::organizationZone($organization);
        $found = collect();
        foreach ($rows as $lead) {
            $attributes = json_decode((string) $lead->attributes, true) ?: [];
            if ($filter !== null && ! LeadFilterMatcher::matches($attributes, $filter)) {
                continue;
            }
            if (! $this->callTimes->open($organization, $listTimes[(int) ($lead->list_id ?? 0)] ?? $callTime, $attributes['state'] ?? null, $now->utc(), $zone)) {
                continue;
            }
            $found->push($lead);
            if ($found->count() >= $limit) {
                break;
            }
        }

        return $found;
    }

    /** @return list<string> the campaign's Dial Statuses */
    public function dialStatuses(int $organization, int $campaign): array
    {
        return self::statuses((string) $this->settings->forCampaign($organization, $campaign)['dial_statuses']);
    }

    /** @return list<string> the codes before the closing "-" (NEW when none are set) */
    public static function statuses(string $text): array
    {
        $statuses = [];
        foreach (preg_split('/\s+/', trim($text)) ?: [] as $token) {
            if ($token === '-') {
                break;
            }
            $code = LeadDialState::code($token);
            if ($code !== '' && ! in_array($code, $statuses, true)) {
                $statuses[] = $code;
            }
        }

        return $statuses === [] ? ['NEW'] : $statuses;
    }

    /**
     * List Order (with its "2nd NEW" kinds read as the base order) and List Order Secondary, as SQL. Returns true for RANDOM, which
     * the caller orders itself.
     */
    private function order(Builder $query, string $order, string $secondary): bool
    {
        $base = trim((string) preg_replace('/\s+[2-6](nd|rd|th) NEW$/i', '', strtoupper(trim($order))));
        if ($base === 'RANDOM') {
            return true;
        }
        $direction = str_starts_with($base, 'UP') ? 'desc' : 'asc';
        $what = trim((string) preg_replace('/^(UP|DOWN)\s*/', '', $base));
        match ($what) {
            // DOWN: the leads loaded first come first; UP: the leads loaded last.
            '' => $query->orderBy('r.id', $direction),
            'PHONE' => $query->orderByRaw(str_replace('attributes', 'r.attributes', LeadDialState::PHONE_SQL).' '.$direction),
            'LAST NAME' => $query->orderByRaw("r.attributes->>'last_name' ".$direction.' nulls last'),
            'COUNT' => $query->orderBy('r.called_count', $direction),
            'LAST CALL TIME' => $query->orderByRaw('r.last_called_at '.$direction.($direction === 'asc' ? ' nulls first' : ' nulls last')),
            'RANK' => $query->orderByRaw("r.attributes->>'rank' ".$direction.' nulls last'),
            'OWNER' => $query->orderByRaw("r.attributes->>'owner' ".$direction.' nulls last'),
            'TIMEZONE' => $query->orderByRaw("r.attributes->>'state' ".$direction.' nulls last'),
            default => null,
        };
        match (strtoupper(trim($secondary))) {
            'LEAD_DESCEND' => $query->orderBy('r.id', 'desc'),
            'CALLTIME_ASCEND' => $query->orderByRaw('r.last_called_at asc nulls first')->orderBy('r.id'),
            'CALLTIME_DESCEND' => $query->orderByRaw('r.last_called_at desc nulls last')->orderBy('r.id'),
            'VENDOR_ASCEND' => $query->orderByRaw("r.attributes->>'vendor_lead_code' asc nulls last")->orderBy('r.id'),
            'VENDOR_DESCEND' => $query->orderByRaw("r.attributes->>'vendor_lead_code' desc nulls last")->orderBy('r.id'),
            default => $query->orderBy('r.id'),
        };

        return false;
    }
}
