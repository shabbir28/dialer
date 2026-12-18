<?php

declare(strict_types=1);

namespace App\Modules\Agents;

use App\Modules\Foundation\Http\ApiResponse;
use App\Modules\Organizations\DirectoryAccess;
use App\Modules\Campaigns\CampaignAccess;
use App\Modules\Identity\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

final class AgentPortalController
{
    public function __construct(private readonly AgentDialerPolicy $dialer, private readonly CampaignAccess $access) {}

    /**
     * The campaigns the member is assigned to, for the header ("you are in this campaign"). A group of a campaign shows as
     * "Campaign › Group"; a Super Admin is on every campaign and gets none listed.
     * @return list<array{id: int, name: string}>
     */
    private function campaigns(User $user, int $organization): array
    {
        if ($user->isSuperAdmin()) {
            return [];
        }
        $allowed = $this->access->ids($user, $organization) ?? [];
        $assigned = DB::table('campaign_assignments as a')->join('campaigns as c', 'c.id', '=', 'a.campaign_id')->leftJoin('campaigns as p', 'p.id', '=', 'c.parent_id')
            ->where('a.organization_id', $organization)->where('a.user_id', $user->id)->whereNull('c.archived_at')->whereIn('c.id', $allowed === [] ? [0] : $allowed)
            ->orderBy('c.name')->get(['c.id', 'c.name', 'p.name as parent_name']);

        return $assigned->map(fn (object $row): array => ['id' => (int) $row->id, 'name' => ($row->parent_name !== null ? $row->parent_name.' › ' : '').$row->name])->values()->all();
    }

    public function show(AgentPortalRequest $request, int $organization): JsonResponse
    {
        DirectoryAccess::scope($request->user(), $organization, 'useSoftphone');

        return ApiResponse::success($request, $this->dialer->state($organization, $request->user()) + ['campaigns' => $this->campaigns($request->user(), $organization)]);
    }

    public function presence(AgentPortalRequest $request, int $organization): JsonResponse
    {
        $state = $this->dialer->setPaused($organization, $request->user(), $request->validated('paused'), $request->validated('pause_code'));

        return ApiResponse::success($request, $state + ['campaigns' => $this->campaigns($request->user(), $organization)]);
    }

    public function action(AgentPortalRequest $request, int $organization): JsonResponse
    {
        $actor = $request->user();
        DirectoryAccess::scope($actor, $organization, 'useSoftphone');
        $state = $this->dialer->state($organization, $actor);
        $action = $request->validated('action');
        $this->dialer->authorize($state, $action);
        abort_if($state['paused'] && in_array($action, ['manual_dial', 'inbound_calls'], true), 409);

        return ApiResponse::success($request, ['mode' => 'simulation', 'action' => $action]);
    }
}
