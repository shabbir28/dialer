<?php

declare(strict_types=1);

namespace App\Modules\Dialing;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * A campaign's hopper, as VICIdial's (AST_VDhopper.pl and vicidial_hopper): the leads chosen ahead of time by the campaign's rules
 * (VicidialLeadPicker), kept up to the campaign's hopper level. The auto dialer takes its next numbers from the hopper, oldest first;
 * a lead leaves it once dialed, or when it no longer qualifies (its status, list, Lead Filter or calling hours changed).
 *
 * Hopper level: the campaign's Minimum Hopper Level; with Automatic Hopper Level Y, VICIdial's
 * ceil(multiplier x agents x Auto Dial Level x 60 / Dial Timeout) when that is more. Never more than MAX_LEVEL.
 * With Auto Trim Hopper Y a hopper holding more than twice its level is trimmed back (the newest leads leave), as VICIdial does.
 */
final class DialHopper
{
    public const MAX_LEVEL = 3000;
    /** At most this many leads are loaded in one round, so a round stays short; a big hopper fills over the next rounds. */
    private const LOAD_PER_ROUND = 500;
    /**
     * When the lists had fewer qualifying leads than the hopper needs and no agent is taking calls, they are looked at again after this
     * many seconds (VICIdial looks once a minute). While agents take calls the hopper is topped up every round.
     */
    private const DRY_SECONDS = 30;

    public function __construct(private readonly VicidialLeadPicker $picker) {}

    /**
     * @param array<string, string> $settings the campaign's VICIdial settings
     */
    public static function level(int $minimum, array $settings, int $agents, float $dialLevel, int $dialTimeout): int
    {
        $level = max(1, min(self::MAX_LEVEL, $minimum));
        if (strtoupper((string) ($settings['use_auto_hopper'] ?? 'N')) === 'Y') {
            $multiplier = (float) ($settings['auto_hopper_multi'] ?? 0.1);
            $auto = (int) ceil(($multiplier > 0 ? $multiplier : 0.1) * $agents * $dialLevel * 60 / max(1, $dialTimeout));
            $level = max($level, min(self::MAX_LEVEL, $auto));
        }

        return $level;
    }

    /** How many leads the campaign's hopper holds now. */
    public static function count(int $organization, int $campaign): int
    {
        return DB::table('dial_hopper')->where('organization_id', $organization)->where('campaign_id', $campaign)->count();
    }

    /**
     * Tops the hopper up to its level with the leads the campaign's rules choose, in its List Order. Leads of lists that are no longer
     * switched on leave the hopper first. $working: an agent of the campaign is taking calls now.
     *
     * @param list<int> $lists the campaign's lists that are switched on
     * @param Builder $leads the campaign's leads that may be dialed (lead_records as r)
     * @return int the leads loaded
     */
    public function fill(int $organization, int $campaign, array $lists, Builder $leads, int $level, bool $trim, bool $working = true): int
    {
        $hopper = fn () => DB::table('dial_hopper')->where('organization_id', $organization)->where('campaign_id', $campaign);
        $hopper()->whereNotIn('list_id', $lists ?: [0])->delete();
        $count = $hopper()->count();
        if ($trim && $count > 2 * $level) {
            $hopper()->whereIn('id', $hopper()->orderByDesc('id')->limit($count - 2 * $level)->pluck('id')->all())->delete();

            return 0;
        }
        if ($count >= $level || (! $working && Cache::has('hopper:dry:'.$campaign))) {
            return 0;
        }
        $want = min($level - $count, self::LOAD_PER_ROUND);
        $leads->whereNotExists(fn ($h) => $h->selectRaw('1')->from('dial_hopper as h')->where('h.campaign_id', $campaign)->whereColumn('h.lead_record_id', 'r.id'));
        $found = $this->picker->candidates($organization, $campaign, $lists, $leads, $want)->pluck('id')->map(fn ($id): int => (int) $id)->all();
        if (count($found) < $want) {
            Cache::put('hopper:dry:'.$campaign, true, self::DRY_SECONDS);
        }
        if ($found === []) {
            return 0;
        }
        $statuses = $this->picker->dialStatuses($organization, $campaign);
        $rows = DB::table('lead_records')->whereIn('id', $found)->get(['id', 'list_id', 'dial_status'])->keyBy('id');
        $insert = [];
        foreach ($found as $id) {
            if (($row = $rows->get($id)) !== null) {
                $insert[] = ['organization_id' => $organization, 'campaign_id' => $campaign, 'lead_record_id' => $id, 'list_id' => (int) $row->list_id,
                    'source' => in_array((string) $row->dial_status, $statuses, true) ? 'S' : 'R', 'created_at' => now()];
            }
        }

        return DB::table('dial_hopper')->insertOrIgnore($insert);
    }

    /**
     * The next leads to dial, oldest in the hopper first, of those that still qualify. Leads that no longer qualify leave the hopper.
     *
     * @param list<int> $lists
     * @return Collection<int, object{id: int, attributes: string}>
     */
    public function next(int $organization, int $campaign, array $lists, Builder $leads, int $count): Collection
    {
        $ids = DB::table('dial_hopper')->where('organization_id', $organization)->where('campaign_id', $campaign)->orderBy('id')->limit($count)
            ->pluck('lead_record_id')->map(fn ($id): int => (int) $id)->all();
        if ($ids === []) {
            return collect();
        }
        $eligible = $this->picker->stillEligible($organization, $campaign, $lists, $leads, $ids);
        $stale = array_values(array_diff($ids, $eligible->pluck('id')->map(fn ($id): int => (int) $id)->all()));
        if ($stale !== []) {
            $this->remove($organization, $campaign, $stale);
        }

        return $eligible;
    }

    /** @param list<int> $leads leads that were dialed (or refused) and leave the hopper */
    public function remove(int $organization, int $campaign, array $leads): void
    {
        DB::table('dial_hopper')->where('organization_id', $organization)->where('campaign_id', $campaign)->whereIn('lead_record_id', $leads)->delete();
    }
}
