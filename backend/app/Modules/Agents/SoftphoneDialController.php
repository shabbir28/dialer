<?php

declare(strict_types=1);

namespace App\Modules\Agents;

use App\Modules\CallControl\CallEventBroadcaster;
use App\Modules\Campaigns\CampaignPolicy;
use App\Modules\CallControl\OriginateGuard;
use App\Modules\Foundation\Http\ApiResponse;
use App\Modules\Organizations\DirectoryAccess;
use App\Modules\Provider\CallProvider;
use App\Modules\Provider\MockCallProvider;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Places a call from the signed-in member's own softphone extension: Asterisk rings that extension first and then
 * dials the destination. The same contact check and lab-number allowlist as click-to-call apply, and the answer says
 * plainly whether the call was handed to the call server or only recorded as a simulation.
 */
final class SoftphoneDialController
{
    public function __invoke(
        SoftphoneDialRequest $request,
        int $organization,
        SoftphoneExtension $extensions,
        AgentDialerPolicy $dialer,
        OriginateGuard $guard,
        SoftphoneDids $dids,
        CallProvider $provider,
        WebRtcEndpoints $endpoints,
        CallEventBroadcaster $stream,
        CampaignPolicy $campaigns,
        \App\Modules\DialPolicy\AreaCodeCallerId $areaCodes,
    ): JsonResponse {
        DirectoryAccess::scope($request->user(), $organization, 'useSoftphone');
        // The member's VICIdial user screen: Agent Call Manual 0 turns manual dialing off.
        abort_unless(app(\App\Modules\Campaigns\CampaignSettings::class)->allows($request->user(), $organization, 'manual_dial'), 403, 'Manual dialing is turned off for your account.');
        $state = $dialer->state($organization, $request->user());
        abort_if($state['paused'], 409, 'Resume availability before starting a call.');
        $dialer->authorize($state, 'manual_dial');
        $destination = $request->validated('destination');
        $line = $extensions->resolve($organization, $request->user());
        if ($line === null) {
            throw ValidationException::withMessages(['destination' => ['No active softphone extension is assigned to you.']]);
        }
        $number = $line->fields['number'];
        abort_if($request->has('expected_extension') && $request->validated('expected_extension') !== $number,
            409, 'Your extension changed. Refresh the softphone before dialing.');
        // The campaign's Manual Dial Filter may limit manual calls to the numbers in its lead lists.
        $refusal = app(\App\Modules\Campaigns\CampaignSettings::class)->manualDialRefusal($request->user(), $organization, $destination);
        if ($refusal !== null) {
            throw ValidationException::withMessages(['destination' => [$refusal]]);
        }
        $eligibility = $guard->check($organization, $destination, 'destination', true);
        // The campaign's CID Group (set on the Admin screens) picks the caller id by the dialed number's area code or the lead's state.
        $cidGroup = \App\Modules\Agents\CidGroup::pick($organization, (string) (app(\App\Modules\Campaigns\CampaignSettings::class)->effective($request->user(), $organization)['settings']['cid_group_id'] ?? ''), $destination);
        abort_if($campaigns->forMember($request->user(), $organization)['approved_manual_only'] && (! $eligibility['eligible'] || $eligibility['reason'] === 'manual_unlisted'),
            403, 'Your campaign allows manual dialing of approved numbers only.');
        $prefix = \App\Modules\Campaigns\CampaignSettings::dialPrefix(app(\App\Modules\Campaigns\CampaignSettings::class)->effective($request->user(), $organization)['settings'] ?? []);
        $input = ['extension' => $number, 'destination' => $prefix.$destination, 'caller_id' => $cidGroup ?: $dids->picked($organization, $request->user(), $line)
            ?: ($areaCodes->for($organization, $destination) ?? ($dids->selected($organization, $request->user(), $line) ?: $extensions->callerId($organization, $number)))];
        // Answering machine detection on manual calls, when the campaign's AMD applies to them (the result is only reported).
        $amdCampaign = (int) (app(\App\Modules\Campaigns\CampaignSettings::class)->effective($request->user(), $organization)['campaign']['id'] ?? 0);
        if ($amdCampaign > 0 && \App\Modules\Dialing\CampaignDialerSettings::amdFor($organization, $amdCampaign, 'manual')) {
            $input += ['amd' => true, 'amd_campaign' => $amdCampaign];
        }
        $endpoint = SoftphoneExtension::browserEndpoint($line, $request->user());
        if ($endpoint !== $number) {
            $input['browser_endpoint'] = $endpoint;
        }
        $live = $eligibility['eligible'] && $provider->supports('click-to-call');
        abort_if($live && $endpoint !== $number && ! $endpoints->supports($number, $endpoint), 409, 'Browser calling is unavailable for this line.');
        try {
            $outcome = $live ? $provider->perform($organization, 'click-to-call', $input) : (new MockCallProvider())->perform($organization, 'click-to-call', $input);
        } catch (RuntimeException) {
            abort(409, 'The call server did not accept the call. Check that it is running and the trunk is configured.');
        }
        $id = DB::transaction(function () use ($organization, $request, $input, $outcome): int {
            return DB::table('call_control_actions')->insertGetId([
                'organization_id' => $organization, 'call_id' => null, 'operation' => 'click-to-call', 'mode' => $outcome['mode'],
                'parameters' => json_encode($input + ['source' => 'softphone', 'user_id' => $request->user()->getKey()], JSON_THROW_ON_ERROR),
                'key_id' => null, 'created_at' => now(),
            ]);
        });
        $stream->publish($organization, ['operation' => 'click-to-call', 'action_id' => $id, 'call_id' => null, 'correlation_id' => null, 'at' => now()->utc()->toISOString()]);

        return ApiResponse::success($request, [
            'id' => $id, 'mode' => $outcome['mode'], 'dispatched' => $outcome['dispatched'],
            'extension' => $input['extension'], 'eligibility' => $eligibility, 'recorded_at' => now()->utc()->toISOString(),
        ]);
    }
}
