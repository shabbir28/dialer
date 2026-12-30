<?php

declare(strict_types=1);

namespace App\Modules\Dialing;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * VICIdial's predictive dial methods for a whole campaign that follows VICIdial rules. Every 15 seconds the level (lines per agent)
 * is adjusted between 1 and the Adaptive Maximum Level: up while agents wait for calls and no customer waits for an agent, down while
 * customers wait. The day's drop rate (customers who answered and left before an agent took them, of all answered calls) is held
 * under the Adaptive Dropped Percentage:
 *
 * - ADAPT_HARD_LIMIT: at or over the limit the level drops to 1 until the rate is under it again.
 * - ADAPT_TAPERED: early in the shift the rate may run up to twice the limit; the room shrinks to the limit itself at the shift's
 *   end (Latest Server Time, HHMM).
 * - ADAPT_AVERAGE: over the limit the level comes down a step at a time instead of to 1.
 *
 * Adapt Intensity Modifier (-40 to 40) makes the steps up bigger and the steps down smaller (or the other way round).
 */
final class AdaptiveDialLevel
{
    private const EVERY_SECONDS = 15;
    private const STEP = 0.1;

    /** Today's drop rate of the campaign's calls, as a percentage of its answered calls. */
    public static function dropPercent(int $organization, array $campaigns, ?CarbonImmutable $now = null): float
    {
        $row = DB::table('auto_dial_attempts')->where('organization_id', $organization)->whereIn('campaign_id', $campaigns ?: [0])
            ->where('created_at', '>=', ($now ?? CarbonImmutable::now())->startOfDay())->where('outcome', 'answered')
            ->selectRaw('count(*) as answered, count(dropped_at) as dropped')->first();

        return $row !== null && (int) $row->answered > 0 ? round((int) $row->dropped * 100 / (int) $row->answered, 2) : 0.0;
    }

    /** @return array{level: float, at: int, drop: float}|null what the whole campaign is dialing at now, when it has adapted */
    public static function current(int $organization, int $root): ?array
    {
        $state = Cache::get(self::key($organization, $root));

        return is_array($state) ? $state : null;
    }

    /**
     * The level to dial at now. $base is the campaign screen's Auto Dial Level (the start), $ready the agents waiting for a call and
     * $waiting the customers waiting for an agent.
     *
     * @param array<string, string> $settings the campaign's VICIdial settings
     */
    public function level(int $organization, int $root, array $settings, string $method, float $base, int $ready, int $waiting, ?CarbonImmutable $now = null): float
    {
        $now ??= CarbonImmutable::now();
        $max = max(1.0, (float) (is_numeric($settings['adaptive_maximum_level'] ?? null) ? $settings['adaptive_maximum_level'] : 3));
        $state = self::current($organization, $root);
        $level = $state !== null ? (float) $state['level'] : max(1.0, min($max, $base));
        if ($state !== null && $now->getTimestamp() - (int) $state['at'] < self::EVERY_SECONDS) {
            return $level;
        }
        $limit = (float) (is_numeric($settings['adaptive_dropped_percentage'] ?? null) ? $settings['adaptive_dropped_percentage'] : 3);
        $group = CampaignDialerSettings::group($organization, $root);
        $drop = self::dropPercent($organization, $group, $now);
        $intensity = max(-40, min(40, (int) ($settings['adaptive_intensity'] ?? 0)));
        $up = self::STEP * 2 ** ($intensity / 20);
        $down = self::STEP * 2 ** (-$intensity / 20);
        $allowed = $method === 'ADAPT_TAPERED' ? $limit * (1 + $this->shiftLeft($organization, $group, (string) ($settings['adaptive_latest_server_time'] ?? '2100'), $now)) : $limit;
        if ($drop >= $allowed) {
            $level = $method === 'ADAPT_AVERAGE' ? $level - $down : 1.0;
        } elseif ($waiting > 0) {
            $level -= $down;
        } elseif ($ready > 0) {
            $level += $up;
        }
        $level = round(max(1.0, min($max, $level)), 2);
        Cache::put(self::key($organization, $root), ['level' => $level, 'at' => $now->getTimestamp(), 'drop' => $drop], 86400);

        return $level;
    }

    /** The part of today's shift still to go (1 at its first call, 0 at the Latest Server Time and after). */
    private function shiftLeft(int $organization, array $group, string $latest, CarbonImmutable $now): float
    {
        if (preg_match('/^([01][0-9]|2[0-3])([0-5][0-9])$/D', trim($latest), $m) !== 1) {
            return 0.0;
        }
        $end = $now->setTime((int) $m[1], (int) $m[2]);
        $first = DB::table('auto_dial_attempts')->where('organization_id', $organization)->whereIn('campaign_id', $group ?: [0])
            ->where('created_at', '>=', $now->startOfDay())->min('created_at');
        $start = $first !== null ? CarbonImmutable::parse($first) : $now;
        $length = $end->getTimestamp() - $start->getTimestamp();
        if ($length <= 0) {
            return 0.0;
        }

        return max(0.0, min(1.0, ($end->getTimestamp() - $now->getTimestamp()) / $length));
    }

    private static function key(int $organization, int $root): string
    {
        return 'autodial:adapt:'.$organization.':'.$root;
    }
}
