<?php

declare(strict_types=1);

namespace App\Modules\Monitoring;

use App\Modules\Agents\SoftphoneExtension;
use App\Modules\Campaigns\CampaignAccess;
use App\Modules\Foundation\Http\ApiResponse;
use App\Modules\Identity\AuditTrail;
use App\Modules\Identity\User;
use App\Modules\Organizations\DirectoryAccess;
use App\Modules\Provider\CallProvider;
use App\Modules\Provider\MockCallProvider;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Lets a supervisor listen in on an agent's live call without being heard. The supervisor's own softphone rings first;
 * when it is answered the call server connects it silently to the agent's call. Team Leads reach only agents who work
 * on one of their campaigns, and every listen request is written to the audit trail.
 */
final class MonitorListenController
{
    public function __invoke(MonitorListenRequest $request, int $organization, SoftphoneExtension $extensions, CampaignAccess $access, CallProvider $provider): JsonResponse
    {
        $viewer = $request->user();
        DirectoryAccess::scope($viewer, $organization);
        abort_unless($viewer->hasPermission('monitoring.listen', $organization), 403, 'You may not listen to calls.');
        $agentId = (int) $request->validated('agent_id');
        abort_if($agentId === (int) $viewer->getKey(), 422, 'You cannot listen to your own call.');

        $agent = User::query()->whereKey($agentId)->where('active', true)
            ->whereIn('id', DB::table('organization_memberships')->where('organization_id', $organization)->select('user_id'))->first();
        abort_if($agent === null, 404, 'This agent is not in this workspace.');
        $allowed = $viewer->hasPermission('campaigns.read', $organization) ? $access->ids($viewer, $organization) : [];
        if ($allowed !== null) {
            abort_unless(DB::table('campaign_assignments')->where('organization_id', $organization)->where('user_id', $agentId)
                ->whereIn('campaign_id', $allowed ?: [0])->exists(), 403, 'This agent does not work on one of your campaigns.');
        }

        $own = $extensions->resolve($organization, $viewer);
        if ($own === null) {
            throw ValidationException::withMessages(['agent_id' => ['You need a softphone extension of your own to listen. Ask an administrator to assign one.']]);
        }
        $theirs = $extensions->resolve($organization, $agent);
        $channel = $theirs === null ? null : $this->liveChannel((string) $theirs->fields['number'], SoftphoneExtension::browserEndpoint($theirs, $agent));
        abort_if($channel === null, 409, $agent->name.' is not on a call right now.');

        $endpoint = SoftphoneExtension::browserEndpoint($own, $viewer);
        $live = $provider->supports('monitor');
        try {
            $outcome = $live ? $provider->perform($organization, 'monitor', ['channel' => $channel, 'endpoint' => $endpoint, 'agent_name' => $agent->name])
                : (new MockCallProvider())->perform($organization, 'monitor', []);
        } catch (RuntimeException) {
            abort(502, 'The call server could not connect you to this call.');
        }
        AuditTrail::record($request, 'monitoring.listen', 'user', $agentId);

        return ApiResponse::success($request, ['agent' => $agent->name, 'mode' => $outcome['mode'], 'dispatched' => $outcome['dispatched'],
            'message' => $outcome['dispatched'] ? 'Your softphone is ringing. Answer it to listen.' : 'Live listening needs live calling through the call server; nothing was connected.']);
    }

    /** The open, answered leg of the agent's extension (a desk phone or a browser phone). */
    private function liveChannel(string $number, string $endpoint): ?string
    {
        $legs = DB::table('call_legs')->whereNull('ended_at')->whereNotNull('answered_at')->where('started_at', '>=', now()->subHours(6))
            ->where('leg_ref', 'like', 'PJSIP/%')->orderByDesc('answered_at')->limit(200)->pluck('leg_ref');
        foreach ($legs as $leg) {
            foreach (array_unique([$number, $endpoint]) as $name) {
                if (preg_match('/^PJSIP\/'.preg_quote($name, '/').'-[0-9a-f]{8}$/D', (string) $leg) === 1) {
                    return (string) $leg;
                }
            }
        }

        return null;
    }
}
