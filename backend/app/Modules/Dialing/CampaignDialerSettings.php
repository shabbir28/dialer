<?php

declare(strict_types=1);

namespace App\Modules\Dialing;

use App\Modules\Leads\UsTimeZones;
use Illuminate\Support\Facades\DB;

/**
 * The dialer settings of a whole campaign (its groups follow it). Dial level 1 to 25 decides how many calls ring together:
 * level 1 rings 1 call, level 2 rings 15, level 3 rings 20, level 4 rings 30, level 5 rings 45, level 6 rings 60 and the
 * levels after that climb to 600 calls at level 25 (see CALLS).
 */
final class CampaignDialerSettings
{
    public const MIN_LEVEL = 1;
    public const MAX_LEVEL = 25;
    public const DEFAULT_TIMEOUT = 37;
    public const MIN_TIMEOUT = 1;
    public const MAX_TIMEOUT = 60;
    /** The most new calls placed for a whole campaign in one round of the auto dialer, chosen per campaign on Call Monitoring. */
    public const DEFAULT_PER_ROUND = 30;
    public const MIN_PER_ROUND = 1;
    public const MAX_PER_ROUND = 100;
    /** The auto dialer's queue for the answered calls of a whole campaign that follows VICIdial rules: only its own agents are members. */
    public static function queueName(int $organization, int $root): string
    {
        return 'org'.$organization.'a'.$root;
    }

    /**
     * The auto dialer queues of the whole campaigns this person is assigned to (directly or through one of its groups).
     *
     * @return list<string>
     */
    public static function queuesOf(int $organization, int $user): array
    {
        $roots = DB::table('campaign_assignments as a')->join('campaigns as c', 'c.id', '=', 'a.campaign_id')
            ->where('a.organization_id', $organization)->where('a.user_id', $user)->whereNull('c.archived_at')
            ->selectRaw('coalesce(c.parent_id, c.id) as root')->distinct()->pluck('root');

        return $roots->map(fn ($root): string => self::queueName($organization, (int) $root))->values()->all();
    }

    /** The choices Call Monitoring offers for calls per round. */
    public const PER_ROUND_CHOICES = [5, 10, 15, 20, 30, 40, 50, 60, 80, 100];

    /** Calls that ring together at each dial level, level 1 first. */
    private const CALLS = [1, 15, 20, 30, 45, 60, 80, 100, 125, 150, 175, 200, 230, 260, 290, 320, 350, 380, 410, 440, 470, 500, 530, 560, 600];

    public static function hopperTarget(int $level): int
    {
        $level = max(self::MIN_LEVEL, min(self::MAX_LEVEL, $level));

        return self::CALLS[$level - 1];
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
     * @return array{campaign_id: int|null, dial_level: int, dial_timeout: int, time_zones: list<string>, states: list<string>, hopper_target: int, calls_per_round: int, vicidial_rules: bool}
     */
    public static function forCampaign(int $organization, int $campaign): ?array
    {
        $row = DB::table('campaign_dialer_settings')->where('organization_id', $organization)->where('campaign_id', self::root($organization, $campaign))->first();

        return $row === null ? self::defaults() : self::describe($row);
    }

    /** Whether answering machine detection listens to this kind of call ('auto' or 'manual') for the campaign (its whole campaign's switch). */
    public static function amdFor(int $organization, int $campaign, string $kind): bool
    {
        $row = DB::table('campaign_dialer_settings')->where('organization_id', $organization)->where('campaign_id', self::root($organization, $campaign))->first();
        $settings = $row === null ? self::defaults() : self::describe($row);

        return $settings['amd_enabled'] && in_array($settings['amd_calls'], [$kind, 'both'], true);
    }

    /** @return array{campaign_id: int, dial_level: int, dial_timeout: int, time_zones: list<string>, states: list<string>, hopper_target: int, calls_per_round: int, vicidial_rules: bool} */
    public static function describe(object $row): array
    {
        $level = (int) $row->dial_level;

        return ['campaign_id' => (int) $row->campaign_id, 'dial_level' => $level, 'dial_timeout' => max(self::MIN_TIMEOUT, min(self::MAX_TIMEOUT, (int) $row->dial_timeout)),
            'time_zones' => array_values((array) (json_decode((string) $row->time_zones, true) ?: [])), 'states' => array_values((array) (json_decode((string) $row->states, true) ?: [])),
            'hopper_target' => self::hopperTarget($level), 'amd_enabled' => (bool) ($row->amd_enabled ?? true), 'amd_calls' => (string) ($row->amd_calls ?? 'auto'),
            'calls_per_round' => max(self::MIN_PER_ROUND, min(self::MAX_PER_ROUND, (int) ($row->calls_per_round ?? self::DEFAULT_PER_ROUND))),
            'vicidial_rules' => (bool) ($row->vicidial_rules ?? false)];
    }

    /** @return array{campaign_id: null, dial_level: int, dial_timeout: int, time_zones: list<string>, states: list<string>, hopper_target: int, calls_per_round: int, vicidial_rules: bool} */
    public static function defaults(): array
    {
        return ['campaign_id' => null, 'dial_level' => 1, 'dial_timeout' => self::DEFAULT_TIMEOUT, 'time_zones' => [], 'states' => [], 'hopper_target' => self::hopperTarget(1), 'amd_enabled' => true, 'amd_calls' => 'auto',
            'calls_per_round' => self::DEFAULT_PER_ROUND, 'vicidial_rules' => false];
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
