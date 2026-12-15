<?php

declare(strict_types=1);

namespace App\Modules\Agents;

use App\Modules\Campaigns\CampaignSettings;
use App\Modules\Identity\User;
use App\Modules\Workspace\ConfigurationRecord;
use Illuminate\Support\Facades\DB;

/**
 * Dial Settings: how a transfer reaches the person it is handed to. A campaign group lists its campaigns, its junior and
 * senior user groups and a default (RINGING or DIRECT); each campaign can override the default. When a junior agent
 * transfers to a senior agent, DIRECT makes the senior's softphone answer by itself; RINGING lets it ring first.
 * Anything not set up here keeps ringing.
 */
final class TransferConnect
{
    public const RINGING = 'RINGING';
    public const DIRECT = 'DIRECT';

    public function __construct(private readonly CampaignSettings $campaigns) {}

    /** The mode for a transfer from this member to this extension. */
    public function modeFor(User $agent, int $organization, string $extension): string
    {
        $campaign = $this->campaigns->effective($agent, $organization)['campaign']['id'] ?? null;
        if ($campaign === null) {
            return self::RINGING;
        }
        $target = ConfigurationRecord::where('organization_id', $organization)->where('kind', 'extension-profiles')->where('fields->number', $extension)->first();
        $from = $this->team($organization, $agent->id);
        $to = $this->team($organization, (int) ($target->fields['assigned_user_id'] ?? 0));

        return $this->resolve($organization, (int) $campaign, $from, $to);
    }

    /** The mode a group's rules give a transfer inside one campaign, from a team to a team. */
    public function resolve(int $organization, int $campaign, ?int $fromTeam, ?int $toTeam): string
    {
        foreach (DB::table('admin_records')->where('organization_id', $organization)->where('kind', 'campaign_group')->orderBy('id')->get(['settings']) as $row) {
            $settings = json_decode((string) $row->settings, true) ?: [];
            if (($settings['active'] ?? 'Y') !== 'Y' || ! in_array($campaign, self::ids((string) ($settings['campaigns'] ?? '')), true)) {
                continue;
            }
            $junior = self::ids((string) ($settings['junior_groups'] ?? ''));
            $senior = self::ids((string) ($settings['senior_groups'] ?? ''));
            // Empty lists mean "everybody"; otherwise the transfer must go from a junior group to a senior group.
            if (($junior !== [] && ! in_array($fromTeam, $junior, true)) || ($senior !== [] && ! in_array($toTeam, $senior, true))) {
                return self::RINGING;
            }
            $own = self::overrides((string) ($settings['campaign_modes'] ?? ''))[$campaign] ?? null;
            $mode = $own ?? (string) ($settings['transfer_connect'] ?? self::RINGING);

            return $mode === self::DIRECT ? self::DIRECT : self::RINGING;
        }

        return self::RINGING;
    }

    private function team(int $organization, int $user): ?int
    {
        $team = DB::table('organization_memberships')->where('organization_id', $organization)->where('user_id', $user)->value('team_id');

        return $team === null ? null : (int) $team;
    }

    /** @return list<int> */
    public static function ids(string $list): array
    {
        return array_values(array_unique(array_map('intval', preg_split('/[^0-9]+/', $list, -1, PREG_SPLIT_NO_EMPTY) ?: [])));
    }

    /** @return array<int, string> campaign id => mode */
    public static function overrides(string $list): array
    {
        $out = [];
        foreach (preg_split('/\s*,\s*/', trim($list), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $pair) {
            if (preg_match('/^([0-9]+)\s*=\s*(RINGING|DIRECT)$/Di', $pair, $m) === 1) {
                $out[(int) $m[1]] = strtoupper($m[2]);
            }
        }

        return $out;
    }
}
