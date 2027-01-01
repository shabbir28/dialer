<?php

declare(strict_types=1);

namespace App\Modules\Inbound;

use App\Modules\Dialing\NextAgentCall;
use App\Modules\Identity\User;
use Illuminate\Support\Facades\DB;

/**
 * VICIdial's In-Groups on the call server. Each active in-group is an Asterisk queue, org<N>i<id>, whose members are the softphones
 * of the agents listed on the in-group (Modify In-Group). A call sent to an in-group (an agent's LOCAL CLOSER transfer) waits there
 * with music until one of those agents is free, for the in-group's Drop Call Seconds, then gets its Drop Action.
 *
 * Which in-groups an agent may transfer to is the campaign's Allowed Transfer Groups (xfer_groups, in-group IDs separated by spaces);
 * its Default Transfer Group comes first.
 */
final class InGroupQueues
{
    public const PATTERN = '/^org([1-9][0-9]*)i([1-9][0-9]*)$/D';

    public static function name(int $organization, int $group): string
    {
        return 'org'.$organization.'i'.$group;
    }

    /** @return list<object{id: int, organization_id: int, code: string, name: string, settings: string}> every active in-group */
    public static function active(?int $organization = null): array
    {
        return DB::table('inbound_groups')->where('active', true)->when($organization !== null, fn ($q) => $q->where('organization_id', $organization))
            ->orderBy('id')->get(['id', 'organization_id', 'code', 'name', 'settings'])->all();
    }

    /** @return list<int> the agents (user ids) listed on an in-group */
    public static function agents(int $group): array
    {
        return DB::table('inbound_group_agents')->where('inbound_group_id', $group)->pluck('user_id')->map(fn ($id): int => (int) $id)->all();
    }

    /** @return array<string, int> extension number => penalty, from each agent's in-group rank (-9..9, the higher rings first) for the rank methods */
    public static function penalties(int $group, string $method, array $extensionOf): array
    {
        $ranks = DB::table('inbound_group_agents')->where('inbound_group_id', $group)->pluck('rank', 'user_id');
        $out = [];
        foreach ($ranks as $user => $rank) {
            $extension = $extensionOf[(int) $user] ?? null;
            if ($extension !== null) {
                $out[$extension] = str_contains($method, 'rank') ? 9 - max(-9, min(9, (int) $rank)) : 0;
            }
        }

        return $out;
    }

    /** The Asterisk strategy of an in-group's Next Agent Call (ring_all rings every free agent at once). */
    public static function strategy(string $method): string
    {
        return match ($method) {
            'ring_all' => 'ringall',
            'oldest_inbound_call_finish', 'oldest_inbound_filtered_call_finish', 'inbound_group_rank_wait_time', 'fewest_calls_campaign_wait_time' => 'leastrecent',
            'fewest_calls', 'fewest_calls_campaign' => 'fewestcalls',
            default => NextAgentCall::strategy($method),
        };
    }

    /**
     * What happens to a call nobody in the in-group takes: Drop Call Seconds (1..3600, VICIdial's default 360) and the Drop Action:
     * IN_GROUP waits in the Drop Transfer Group's queue (another active in-group of the workspace); anything else hangs up for now.
     *
     * @param array<string, string> $settings the in-group's settings (InboundGroupSettings::resolve)
     * @return array{drop_seconds: int, drop_action: string, drop_queue?: string}
     */
    public static function drop(int $organization, int $group, array $settings): array
    {
        $seconds = trim((string) ($settings['drop_call_seconds'] ?? ''));
        $plan = ['drop_seconds' => ctype_digit($seconds) && (int) $seconds > 0 ? min(3600, (int) $seconds) : 360, 'drop_action' => 'HANGUP'];
        if (strtoupper((string) ($settings['drop_action'] ?? '')) === 'IN_GROUP') {
            $target = DB::table('inbound_groups')->where('organization_id', $organization)->where('active', true)->where('code', trim((string) ($settings['drop_inbound_group'] ?? '')))->value('id');
            if ($target !== null && (int) $target !== $group) {
                $plan = ['drop_seconds' => $plan['drop_seconds'], 'drop_action' => 'IN_GROUP', 'drop_queue' => self::name($organization, (int) $target)];
            }
        }

        return $plan;
    }

    /**
     * The in-groups this member may send a call to: their campaign's Allowed Transfer Groups that are active, the Default Transfer
     * Group first. Empty for a member whose campaign allows none.
     *
     * @return list<array{id: string, name: string, code: string, group: int}>
     */
    public static function allowedFor(User $user, int $organization): array
    {
        $settings = app(\App\Modules\Campaigns\CampaignSettings::class)->effective($user, $organization)['settings'] ?? [];
        $codes = array_values(array_filter(preg_split('/[\s,]+/', (string) ($settings['xfer_groups'] ?? '')) ?: [], fn (string $code): bool => preg_match('/^[A-Za-z0-9_]{1,20}$/D', $code) === 1));
        if ($codes === []) {
            return [];
        }
        $default = (string) ($settings['default_xfer_group'] ?? '');
        $rows = DB::table('inbound_groups')->where('organization_id', $organization)->where('active', true)->whereIn('code', $codes)->orderBy('code')->get(['id', 'code', 'name'])
            ->sortBy(fn ($row): int => $row->code === $default ? 0 : 1)->values();

        return $rows->map(fn ($row): array => ['id' => self::name($organization, (int) $row->id), 'name' => $row->code.' - '.$row->name, 'code' => (string) $row->code, 'group' => (int) $row->id])->all();
    }

    /** @return list<string> the in-group queues whose agent list includes this member (their waiting calls show on the member's Queue list) */
    public static function memberOf(int $organization, int $user): array
    {
        return DB::table('inbound_group_agents as a')->join('inbound_groups as g', 'g.id', '=', 'a.inbound_group_id')
            ->where('g.organization_id', $organization)->where('g.active', true)->where('a.user_id', $user)->pluck('g.id')
            ->map(fn ($id): string => self::name($organization, (int) $id))->all();
    }
}
