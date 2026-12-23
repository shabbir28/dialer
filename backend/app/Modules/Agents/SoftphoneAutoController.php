<?php

declare(strict_types=1);

namespace App\Modules\Agents;

use App\Modules\Campaigns\CampaignAccess;
use App\Modules\Foundation\Http\ApiResponse;
use App\Modules\Organizations\DirectoryAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

final class SoftphoneAutoController
{
    public function __invoke(
        SoftphoneRequest $request,
        int $organization,
        SoftphoneExtension $extensions,
        AgentDialerPolicy $dialer,
        SoftphoneAutoLead $leads,
        AgentCallbacks $callbacks,
        LeadQueue $queue,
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
        // A validator is never given a lead from the list; they only take calls that are transferred to them.
        if (\App\Modules\Agents\Validators::is($organization, (int) $actor->getKey())) {
            return ApiResponse::success($request, ['mode' => 'simulation', 'lead' => null])->header('Cache-Control', 'private, no-store');
        }
        // Next-Dial My Callbacks: a callback that is due to this agent is dialed before the next ordinary lead.
        $due = $callbacks->dueSubjects($actor, $organization);
        $lead = $due === [] ? null : $leads->next($organization, 0, $campaignIds, $due);
        if ($lead !== null) {
            $callbacks->startFor($actor, $organization, (string) DB::table('lead_records')->where('id', $lead->id)->value('subject_ref'));
        }
        // A campaign saved on the VICIdial screens orders the leads by its own settings; any other keeps the plain order.
        $lead ??= $queue->applies($actor, $organization)
            ? $queue->next($actor, $organization, $campaignIds, $request->integer('after_id'))
            : $leads->next($organization, $request->integer('after_id'), $campaignIds);

        return ApiResponse::success($request, [
            'mode' => 'simulation',
            'lead' => $lead,
        ])->header('Cache-Control', 'private, no-store');
    }
}
