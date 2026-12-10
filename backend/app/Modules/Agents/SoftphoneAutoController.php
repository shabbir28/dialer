<?php

declare(strict_types=1);

namespace App\Modules\Agents;

use App\Modules\Campaigns\CampaignAccess;
use App\Modules\Foundation\Http\ApiResponse;
use App\Modules\Organizations\DirectoryAccess;
use Illuminate\Http\JsonResponse;

final class SoftphoneAutoController
{
    public function __invoke(
        SoftphoneRequest $request,
        int $organization,
        SoftphoneExtension $extensions,
        AgentDialerPolicy $dialer,
        SoftphoneAutoLead $leads,
    ): JsonResponse {
        $actor = $request->user();
        DirectoryAccess::scope($actor, $organization, 'useSoftphone');
        // Agents and custom-role members rehearse only the campaign lists assigned to them, without browsing lead lists.
        $ownLeadsOnly = $actor->isAgent() || $actor->isCustomRole();
        abort_unless($ownLeadsOnly || ($actor->hasPermission('leads.read', $organization) && $actor->tokenCan('leads.read')), 403);
        $state = $dialer->state($organization, $actor);
        $dialer->authorize($state, 'manual_dial');
        abort_if($state['paused'], 409, 'Resume your extension before starting Active mode.');
        abort_unless($extensions->resolve($organization, $actor)?->id === $request->integer('extension_id'),
            409, 'Select an active extension before starting Active mode.');

        // Before campaign assignments are installed, regular members can use shared lists only.
        $campaignIds = $actor->isSuperAdmin() ? null : [];
        if (!$actor->isSuperAdmin() && ($ownLeadsOnly || $actor->hasPermission('campaigns.read', $organization)) && class_exists(CampaignAccess::class)) {
            $campaignIds = app(CampaignAccess::class)->ids($actor, $organization);
        }
        return ApiResponse::success($request, [
            'mode' => 'simulation',
            'lead' => $leads->next($organization, $request->integer('after_id'), $campaignIds),
        ])->header('Cache-Control', 'private, no-store');
    }
}
