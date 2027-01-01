<?php

declare(strict_types=1);

namespace App\Modules\Agents;

use App\Modules\CallControl\CallEventBroadcaster;
use App\Modules\Foundation\Http\ApiResponse;
use App\Modules\Organizations\DirectoryAccess;
use App\Modules\Provider\AsteriskCallProvider;
use App\Modules\Provider\CallProvider;
use App\Modules\Provider\MockCallProvider;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Controls on the signed-in member's current call: warm transfer (consult another extension or an outside number, join
 * all three, then leave), transfer to the workspace queue, and pausing or resuming the recording. Each action works only on the
 * member's own active call, and every action is recorded. Without live calling nothing is moved and the answer says so.
 */
final class SoftphoneControlController
{
    public function __construct(
        private readonly SoftphoneExtension $extensions,
        private readonly CallProvider $provider,
        private readonly CallEventBroadcaster $stream,
        private readonly SoftphoneCallLookup $calls,
        private readonly AgentDialerPolicy $dialer,
    ) {}

    public function warmStart(SoftphoneControlRequest $request, int $organization): JsonResponse
    {
        abort_unless(app(\App\Modules\Campaigns\CampaignSettings::class)->allows($request->user(), $organization, 'transfers'), 403, 'Transfers are turned off for your account.');
        [$line, $call, $customer] = $this->mine($request, $organization, 'threeway');
        if ($request->has('queue')) {
            return $this->consultInGroup($request, $organization, $line, $call, $customer);
        }
        $number = $request->validated('number');
        $contact = SoftphoneLiveController::contact($request, $organization);
        $number = $contact['number'] ?? $number;
        // One of this workspace's own numbers that rings an extension: the consult goes straight to that extension, not out to the carrier and back in.
        $own = $number === null ? null : OwnNumbers::extensionFor($organization, (string) $number);
        abort_if($own !== null && $own === (string) $line->fields['number'], 422, 'That number rings your own extension.');
        if ($own !== null) {
            $number = null;
        }
        if ($number !== null) {
            // An outside number: the carrier trunk rings it into the consult room, showing the agent's manual-call caller id.
            $outside = OutsideTransfer::showingCustomer(app(OutsideTransfer::class)->prepare($request->user(), $organization, $line, (string) $number), $call->customer_number ?? null);
            abort_if($call !== null && Cache::has($this->key($organization, (int) $call->id)), 409, 'A warm transfer is already in progress.');
            $target = $outside['destination'];
            $logged = ['number' => $target];
            $connect = 'RINGING';
            $leg = ['destination' => $target, 'caller_id' => $outside['caller_id']];
            $consult = 'PJSIP/'.AsteriskCallProvider::TRUNK.'-';
        } else {
            $target = $own ?? ($request->boolean('campaign') ? SoftphoneLiveController::campaignAgent($request, $organization, $this->extensions, (string) $line->fields['number']) : (string) $request->validated('extension'));
            $known = collect(\App\Modules\Campaigns\TransferRouting::filter($organization, (int) $request->user()->getKey(), $this->extensions->directory($organization)))->pluck('number')->all();
            abort_unless(in_array($target, $known, true) && $target !== (string) $line->fields['number'], 422, 'Choose another extension in this workspace.');
            abort_if($call !== null && Cache::has($this->key($organization, (int) $call->id)), 409, 'A warm transfer is already in progress.');
            $this->requireAvailable($organization, $target);
            $logged = ['extension' => $target] + ($request->boolean('campaign') ? ['campaign' => true] : []);
            $connect = app(TransferConnect::class)->modeFor($request->user(), $organization, $target);
            $leg = ['extension' => $target, 'connect' => $connect];
            $consult = 'PJSIP/'.$target.'-';
        }
        $outsideLeg = $number !== null;
        $room = 'c-'.bin2hex(random_bytes(5));
        $outcome = $this->perform($organization, 'warm-start', $customer, $leg + [
            'room' => $room, 'agent_channel' => (string) ($call->agent_channel ?? ''), 'from' => (string) $line->fields['number'],
        ] + (! $outsideLeg && ! empty($call->customer_number) ? ['customer_number' => (string) $call->customer_number] : []));
        if ($outcome['dispatched'] && $call !== null) {
            Cache::put($this->key($organization, (int) $call->id), ['room' => $room, 'extension' => $target, 'consult' => $consult, 'merged' => false, 'hidden' => $contact !== null], 7200);
        }

        return $this->answer($request, $organization, 'warm-start', $logged, $outcome, ['state' => $outcome['dispatched'] ? 'consulting' : 'none', 'connect' => $connect] + ($number === null && $contact === null ? ['extension' => $target] : []));
    }

    /**
     * A consultative (3-way) transfer to an in-group, as VICIdial's LOCAL CLOSER with Consultative: the agent and the customer go into
     * the consult room and keep talking while the in-group's queue rings its agents; the first one who answers joins the room. The agent
     * then leaves (the customer stays with that agent) or cancels. The queue is reached through a Local channel named after the room, so
     * only this consult is ever cancelled. It waits at most the in-group's Drop Call Seconds (up to 10 minutes).
     */
    private function consultInGroup(SoftphoneControlRequest $request, int $organization, object $line, ?object $call, ?string $customer): JsonResponse
    {
        $queue = (string) $request->validated('queue');
        $group = collect(\App\Modules\Inbound\InGroupQueues::allowedFor($request->user(), $organization))->firstWhere('id', $queue);
        abort_if($group === null, 422, 'Choose one of your campaign\'s transfer groups.');
        abort_if($call !== null && Cache::has($this->key($organization, (int) $call->id)), 409, 'A warm transfer is already in progress.');
        $settings = \App\Modules\Inbound\InboundGroupSettings::resolve(json_decode((string) DB::table('inbound_groups')->where('id', $group['group'])->value('settings'), true) ?: []);
        $wait = min(600, \App\Modules\Inbound\InGroupQueues::drop($organization, $group['group'], $settings)['drop_seconds']);
        $room = 'c-'.bin2hex(random_bytes(5));
        $outcome = $this->perform($organization, 'warm-start', $customer, [
            'queue' => $queue, 'room' => $room, 'wait_seconds' => $wait, 'agent_channel' => (string) ($call->agent_channel ?? ''), 'from' => (string) $line->fields['number'],
        ] + (! empty($call->customer_number) ? ['customer_number' => (string) $call->customer_number] : []));
        if ($outcome['dispatched'] && $call !== null) {
            Cache::put($this->key($organization, (int) $call->id), ['room' => $room, 'extension' => $group['code'], 'consult' => self::inGroupLeg($queue, $room), 'merged' => false, 'hidden' => false], 7200);
        }

        return $this->answer($request, $organization, 'warm-start', ['in_group' => $group['code']], $outcome,
            ['state' => $outcome['dispatched'] ? 'consulting' : 'none', 'connect' => 'QUEUE', 'extension' => $group['code']]);
    }

    /** The name the consult room sees for an in-group consult: the Local channel that carries the in-group's agent (see dialer-ingroup-consult). */
    public static function inGroupLeg(string $queue, string $room): string
    {
        return 'Local/'.$queue.'-'.$room.'@dialer-ingroup-consult-';
    }

    /** A call goes only to an extension whose person is signed in, not paused and not on another call. */
    private function requireAvailable(int $organization, string $target): void
    {
        $status = $this->extensions->presence($organization, [$target])[$target] ?? 'offline';
        abort_unless($status === 'available', 422, match ($status) {
            'on_call' => 'Extension '.$target.' is on another call. Try again when it is free.',
            'paused' => 'Extension '.$target.' is paused.',
            default => 'Extension '.$target.' is offline.',
        });
    }

    public function warmState(SoftphoneControlRequest $request, int $organization): JsonResponse
    {
        DirectoryAccess::scope($request->user(), $organization, 'useSoftphone');
        $line = $this->extensions->resolve($organization, $request->user());
        $call = $line === null ? null : $this->calls->active($organization, SoftphoneExtension::browserEndpoint($line, $request->user()));
        $warm = $call === null ? null : Cache::get($this->key($organization, (int) $call->id));
        $joined = false;
        if (is_array($warm)) {
            $joined = collect((array) Cache::get('confbridge:'.$warm['room'], []))->contains(fn (string $channel): bool => str_starts_with($channel, self::consultLeg($warm)));
        }

        return ApiResponse::success($request, [
            'state' => ! is_array($warm) ? 'none' : ($warm['merged'] ? 'conference' : 'consulting'),
            // A named transfer number is never sent back to the agent's screen.
            'extension' => is_array($warm) && empty($warm['hidden']) ? $warm['extension'] : null,
            'consult_joined' => $joined,
        ])->header('Cache-Control', 'no-store');
    }

    public function warmMerge(SoftphoneControlRequest $request, int $organization): JsonResponse
    {
        return $this->finishWarm($request, $organization, 'warm-merge');
    }

    public function warmCancel(SoftphoneControlRequest $request, int $organization): JsonResponse
    {
        return $this->finishWarm($request, $organization, 'warm-cancel');
    }

    public function queueTransfer(SoftphoneControlRequest $request, int $organization): JsonResponse
    {
        abort_unless(app(\App\Modules\Campaigns\CampaignSettings::class)->allows($request->user(), $organization, 'transfers'), 403, 'Transfers are turned off for your account.');
        [, , $customer] = $this->mine($request, $organization, 'transfer');
        $queue = (string) $request->validated('queue');
        // An in-group of the campaign's Allowed Transfer Groups (VICIdial's LOCAL CLOSER): the customer waits there for its agents.
        $inGroup = collect(\App\Modules\Inbound\InGroupQueues::allowedFor($request->user(), $organization))->firstWhere('id', $queue);
        if ($inGroup !== null) {
            $settings = \App\Modules\Inbound\InboundGroupSettings::resolve(json_decode((string) DB::table('inbound_groups')->where('id', $inGroup['group'])->value('settings'), true) ?: []);
            $outcome = $this->perform($organization, 'queue-transfer', $customer, ['queue' => $queue] + \App\Modules\Inbound\InGroupQueues::drop($organization, $inGroup['group'], $settings));

            return $this->answer($request, $organization, 'queue-transfer', ['queue' => $queue, 'in_group' => $inGroup['code']], $outcome, ['queue' => $queue]);
        }
        abort_unless($queue === self::queueName($organization), 422, 'Choose the workspace queue or one of your campaign\'s transfer groups.');
        abort_if(\App\Modules\Campaigns\TransferRouting::allowedExtensions($organization, (int) $request->user()->getKey()) !== null, 422, 'Your campaign transfers to a set campaign or user group, not to the workspace queue.');
        $outcome = $this->perform($organization, 'queue-transfer', $customer, ['queue' => $queue]);

        return $this->answer($request, $organization, 'queue-transfer', ['queue' => $queue], $outcome, ['queue' => $queue]);
    }

    /** Sends the customer of the agent's outbound call to the bot that the Bots screen set to "outbound call transfer" for the agent's campaign. */
    public function botTransfer(SoftphoneControlRequest $request, int $organization): JsonResponse
    {
        abort_unless(app(\App\Modules\Campaigns\CampaignSettings::class)->allows($request->user(), $organization, 'transfers'), 403, 'Transfers are turned off for your account.');
        [, , $customer] = $this->mine($request, $organization, 'transfer');
        $bot = \App\Modules\Voice\VoiceBots::transferBotFor($organization, (int) $request->user()->getKey());
        abort_if($bot === null, 422, 'No bot is set up for outbound call transfer in your campaign.');
        $outcome = $this->perform($organization, 'bot-transfer', $customer, ['bot_did' => $bot['did'], 'bot_endpoint' => $bot['endpoint']]);

        return $this->answer($request, $organization, 'bot-transfer', ['bot' => $bot['name']], $outcome, ['bot' => $bot['name']]);
    }

    public function recording(SoftphoneControlRequest $request, int $organization): JsonResponse
    {
        abort_unless(app(\App\Modules\Campaigns\CampaignSettings::class)->allows($request->user(), $organization, 'recording'), 403, 'Recording control is turned off for your account.');
        [, , $customer] = $this->mine($request, $organization, 'record');
        $action = (string) $request->validated('action');
        $outcome = $this->perform($organization, 'recording', $customer, ['state' => $action]);

        return $this->answer($request, $organization, 'recording-'.$action, ['action' => $action], $outcome, ['recording' => $outcome['dispatched'] ? ($action === 'pause' ? 'paused' : 'recording') : 'unavailable']);
    }

    public static function queueName(int $organization): string
    {
        return 'org'.$organization.'support';
    }

    private function finishWarm(SoftphoneControlRequest $request, int $organization, string $operation): JsonResponse
    {
        [, $call, $customer] = $this->mine($request, $organization, $operation === 'warm-merge' ? 'threeway' : null);
        abort_if($call === null, 409, 'You have no active call.');
        $warm = Cache::get($this->key($organization, (int) $call->id));
        abort_unless(is_array($warm), 409, 'No warm transfer is in progress.');
        $consult = collect((array) Cache::get('confbridge:'.$warm['room'], []))->first(fn (string $channel): bool => str_starts_with($channel, self::consultLeg($warm) ) && $channel !== $customer);
        if ($operation === 'warm-cancel' && $consult === null) {
            // The consulted person has not joined the room yet (still ringing): that ringing leg is the one to end, never the customer's or the agent's.
            $consult = DB::table('call_legs')->whereNull('ended_at')->where('leg_ref', 'like', self::consultLeg($warm).'%')
                ->where('leg_ref', '!=', (string) $customer)->where('leg_ref', '!=', (string) ($call->agent_channel ?? ''))
                ->where('started_at', '>=', now()->subMinutes(5))->orderByDesc('started_at')->value('leg_ref');
        }
        // A 3-way needs the consulted person in the room: the agent leaving with nobody else there would leave the customer alone.
        abort_if($operation === 'warm-merge' && $consult === null, 409, 'The person you are consulting has not joined the call yet.');
        $parameters = ['room' => $warm['room'], 'consult_channel' => (string) $consult];
        // Cancelling while the consulted extension is still ringing: its ringing leg is not tracked, so it is found by the extension's own channel name.
        // (An extension is on one call at a time, and it was free when the consult started. An outside number's trunk leg is never matched this way.)
        if ($operation === 'warm-cancel' && $consult === null && preg_match('/^PJSIP\/[0-9]{2,8}-$/D', self::consultLeg($warm)) === 1) {
            $parameters['consult_prefix'] = self::consultLeg($warm);
        }
        // An in-group consult still waiting for one of its agents: its Local channel (named after this room only) is ended, so it leaves the queue.
        if ($operation === 'warm-cancel' && $consult === null && str_starts_with(self::consultLeg($warm), 'Local/')) {
            $parameters['consult_prefix'] = self::consultLeg($warm);
        }
        $outcome = $this->perform($organization, $operation, $customer, $parameters);
        if ($outcome['dispatched']) {
            if ($operation === 'warm-merge') {
                Cache::put($this->key($organization, (int) $call->id), [...$warm, 'merged' => true], 7200);
            } else {
                Cache::forget($this->key($organization, (int) $call->id));
            }
        }

        return $this->answer($request, $organization, $operation, ['extension' => $warm['extension']], $outcome,
            ['state' => $operation === 'warm-merge' ? 'conference' : 'none', 'extension' => empty($warm['hidden']) ? $warm['extension'] : null]);
    }

    /** @return array{0: \App\Modules\Workspace\ConfigurationRecord, 1: ?object, 2: ?string} */
    private function mine(SoftphoneControlRequest $request, int $organization, ?string $needs = null): array
    {
        DirectoryAccess::scope($request->user(), $organization, 'useSoftphone');
        if ($needs !== null) {
            // Group restrictions and published campaign options can each remove the ability.
            $this->dialer->authorize($this->dialer->state($organization, $request->user()), $needs);
        }
        $line = $this->extensions->resolve($organization, $request->user());
        abort_if($line === null, 422, 'No active softphone extension is assigned to you.');
        $call = $this->calls->active($organization, SoftphoneExtension::browserEndpoint($line, $request->user()));

        return [$line, $call, $call === null ? null : $this->calls->customerChannel((int) $call->id)];
    }

    /**
     * @param array<string, mixed> $parameters
     * @return array{mode: string, dispatched: bool, provider_ref: string}
     */
    private function perform(int $organization, string $operation, ?string $customer, array $parameters): array
    {
        $input = $parameters + ['channel' => (string) $customer];
        $live = $customer !== null && $this->provider->supports($operation);
        try {
            return $live ? $this->provider->perform($organization, $operation, $input) : (new MockCallProvider())->perform($organization, $operation, $input);
        } catch (RuntimeException) {
            abort(409, 'The call server did not accept the request.');
        }
    }

    /**
     * @param array<string, mixed> $logged
     * @param array{mode: string, dispatched: bool, provider_ref: string} $outcome
     * @param array<string, mixed> $extra
     */
    private function answer(SoftphoneControlRequest $request, int $organization, string $operation, array $logged, array $outcome, array $extra): JsonResponse
    {
        $id = DB::table('call_control_actions')->insertGetId([
            'organization_id' => $organization, 'call_id' => null, 'operation' => $operation, 'mode' => $outcome['mode'],
            'parameters' => json_encode($logged + ['source' => 'softphone', 'user_id' => $request->user()->getKey()], JSON_THROW_ON_ERROR),
            'key_id' => null, 'created_at' => now(),
        ]);
        $this->stream->publish($organization, ['operation' => $operation, 'action_id' => $id, 'call_id' => null, 'correlation_id' => null, 'at' => now()->utc()->toISOString()]);

        return ApiResponse::success($request, ['id' => $id, 'mode' => $outcome['mode'], 'dispatched' => $outcome['dispatched']] + $extra);
    }

    /**
     * How the consulted person's channel is named in the consult room: the extension's own, or the carrier trunk's for an outside number.
     *
     * @param array<string, mixed> $warm
     */
    private static function consultLeg(array $warm): string
    {
        return (string) ($warm['consult'] ?? 'PJSIP/'.$warm['extension'].'-');
    }

    private function key(int $organization, int $call): string
    {
        return 'warm:'.$organization.':'.$call;
    }
}
