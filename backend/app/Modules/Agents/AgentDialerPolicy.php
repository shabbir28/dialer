<?php

declare(strict_types=1);

namespace App\Modules\Agents;

use App\Modules\Campaigns\CampaignPolicy;
use App\Modules\Identity\User;
use App\Modules\Organizations\DirectoryAccess;
use App\Modules\Organizations\DialerRestrictions;
use Illuminate\Support\Facades\DB;

final class AgentDialerPolicy
{
    public function state(int $organization, User $actor): array
    {
        $membership = DB::table('organization_memberships as membership')
            ->leftJoin('organization_teams as team', function ($join): void {
                $join->on('team.id', '=', 'membership.team_id')->on('team.organization_id', '=', 'membership.organization_id');
            })
            ->where('membership.organization_id', $organization)->where('membership.user_id', $actor->id)
            ->firstOrFail(['membership.agent_paused', 'team.id', 'team.name', 'team.dialer_restrictions']);
        $denied = json_decode($membership->dialer_restrictions ?? '[]', true, flags: JSON_THROW_ON_ERROR);
        // Published campaign options can only remove abilities from the group's own permissions.
        // Personal call history is closed for every agent, whatever the group or campaign allows.
        $denied = array_values(array_unique([...$denied, 'call_history', ...app(CampaignPolicy::class)->forMember($actor, $organization)['denied']]));

        return [
            'mode' => 'simulation',
            'paused' => $membership->agent_paused,
            'group' => $membership->id === null ? null : ['id' => $membership->id, 'name' => $membership->name],
            'permissions' => array_values(array_diff(DialerRestrictions::KEYS, $denied)),
        ];
    }

    public function setPaused(int $organization, User $actor, bool $paused): array
    {
        return DB::transaction(function () use ($organization, $actor, $paused): array {
            DirectoryAccess::scope($actor, $organization, 'useSoftphone', true);
            $state = $this->state($organization, $actor);
            if ($paused) {
                $this->authorize($state, 'pause');
            }
            DB::table('organization_memberships')->where('organization_id', $organization)->where('user_id', $actor->id)
                ->update(['agent_paused' => $paused, 'agent_status_at' => now()]);
            return [...$state, 'paused' => $paused];
        }, 3);
    }

    /** Record the softphone's call phase. A repeated phase only refreshes the heartbeat; 'idle' clears the call. */
    public function setCallState(int $organization, User $actor, string $phase): void
    {
        DirectoryAccess::scope($actor, $organization, 'useSoftphone', true);
        $membership = DB::table('organization_memberships')->where('organization_id', $organization)->where('user_id', $actor->id);
        $now = now();
        if ($phase === 'idle') {
            $membership->update(['agent_call_state' => null, 'agent_call_state_at' => null, 'agent_call_seen_at' => null]);
            return;
        }
        $changed = (clone $membership)->where(fn ($q) => $q->whereNull('agent_call_state')->orWhere('agent_call_state', '<>', $phase))
            ->update(['agent_call_state' => $phase, 'agent_call_state_at' => $now, 'agent_call_seen_at' => $now]);
        if ($changed === 0) {
            $membership->update(['agent_call_seen_at' => $now]);
        }
    }

    public function authorize(array $state, string ...$actions): void
    {
        abort_if(array_diff($actions, $state['permissions']) !== [], 403);
    }
}
