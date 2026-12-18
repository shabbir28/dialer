<?php

declare(strict_types=1);

namespace App\Modules\Dialing;

use App\Modules\Leads\UsTimeZones;
use Illuminate\Support\Facades\DB;

/**
 * The dialer settings of a whole campaign (its groups follow it). Dial level 1 to 25 decides how many calls ring together:
 * 1 is 10 calls, 2 is 20, 3 is 30, 4 is 50, 5 is 60, 6 is 70, 7 is 90, 8 is 110 and every level after that adds 20.
 */
final class CampaignDialerSettings
{
    public const MIN_LEVEL = 1;
    public const MAX_LEVEL = 25;
    public const DEFAULT_TIMEOUT = 37;
    public const MIN_TIMEOUT = 10;
    public const MAX_TIMEOUT = 90;
    private const LADDER = [1 => 10, 2 => 20, 3 => 30, 4 => 50, 5 => 60, 6 => 70, 7 => 90, 8 => 110];

    public static function hopperTarget(int $level): int
    {
        $level = max(self::MIN_LEVEL, min(self::MAX_LEVEL, $level));

        return self::LADDER[$level] ?? self::LADDER[8] + 20 * ($level - 8);
    }

    /** The campaign the settings live on: a group follows the campaign it belongs to. */
    public static function root(int $organization, int $campaign): int
    {
        $parent = DB::table('campaigns')->where('organization_id', $organization)->where('id', $campaign)->value('parent_id');

        return $parent === null ? $campaign : (int) $parent;
    }

    /** @return list<int> the campaign and its groups */
    public static function group(int $organization, int $root): array
    {
        return DB::table('campaigns')->where('organization_id', $organization)->where(fn ($q) => $q->where('id', $root)->orWhere('parent_id', $root))->pluck('id')->map(fn ($id): int => (int) $id)->all();
    }

    /**
     * What was saved for the whole campaign; a campaign nobody configured uses the defaults (level 1, 37 seconds, every zone and state).
     *
     * @return array{campaign_id: int|null, dial_level: int, dial_timeout: int, time_zones: list<string>, states: list<string>, hopper_target: int}
     */
    public static function forCampaign(int $organization, int $campaign): ?array
    {
        $row = DB::table('campaign_dialer_settings')->where('organization_id', $organization)->where('campaign_id', self::root($organization, $campaign))->first();

        return $row === null ? self::defaults() : self::describe($row);
    }

    /** @return array{campaign_id: int, dial_level: int, dial_timeout: int, time_zones: list<string>, states: list<string>, hopper_target: int} */
    public static function describe(object $row): array
    {
        $level = (int) $row->dial_level;

        return ['campaign_id' => (int) $row->campaign_id, 'dial_level' => $level, 'dial_timeout' => (int) $row->dial_timeout,
            'time_zones' => array_values((array) (json_decode((string) $row->time_zones, true) ?: [])), 'states' => array_values((array) (json_decode((string) $row->states, true) ?: [])),
            'hopper_target' => self::hopperTarget($level)];
    }

    /** @return array{campaign_id: null, dial_level: int, dial_timeout: int, time_zones: list<string>, states: list<string>, hopper_target: int} */
    public static function defaults(): array
    {
        return ['campaign_id' => null, 'dial_level' => 1, 'dial_timeout' => self::DEFAULT_TIMEOUT, 'time_zones' => [], 'states' => [], 'hopper_target' => self::hopperTarget(1)];
    }

    /**
     * The states a campaign may dial: null when it is not limited, otherwise the chosen states that are also in the chosen time zones.
     *
     * @param array{time_zones: list<string>, states: list<string>} $settings
     * @return list<string>|null
     */
    public static function allowedStates(array $settings): ?array
    {
        $byZone = $settings['time_zones'] === [] ? null : UsTimeZones::statesOf($settings['time_zones']);
        $chosen = $settings['states'] === [] ? null : $settings['states'];
        if ($byZone === null) {
            return $chosen;
        }

        return $chosen === null ? $byZone : array_values(array_intersect($chosen, $byZone));
    }
}
