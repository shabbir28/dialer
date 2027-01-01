<?php

declare(strict_types=1);

namespace App\Modules\Agents;

use App\Modules\CallControl\CallEventBroadcaster;
use App\Modules\Foundation\Http\ApiResponse;
use App\Modules\Organizations\DirectoryAccess;
use App\Modules\Provider\CallProvider;
use App\Modules\Provider\MockCallProvider;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * What the call server says about the signed-in member's current call (so the screen only starts its timer once the
 * other person has really answered), who the call can be transferred to, and the transfer itself.
 */
final class SoftphoneLiveController
{
    public function state(SoftphoneLiveRequest $request, int $organization, SoftphoneExtension $extensions, SoftphoneCallLookup $calls): JsonResponse
    {
        DirectoryAccess::scope($request->user(), $organization, 'useSoftphone');
        $line = $extensions->resolve($organization, $request->user());
        $call = $line === null ? null : $calls->mine($organization, SoftphoneExtension::browserEndpoint($line, $request->user()), $request->validated('since'));
        if ($call === null) {
            return ApiResponse::success($request, ['state' => 'none', 'call_id' => null, 'connected_seconds' => null, 'recording' => false])->header('Cache-Control', 'no-store');
        }
        $answered = DB::table('call_legs')->where('call_id', $call->id)->whereNotNull('answered_at')->whereNull('ended_at')->min('answered_at');
        $state = ($call->state !== 'active' || $call->leg_ended !== null) ? 'ended' : ($answered !== null ? 'connected' : 'ringing');

        return ApiResponse::success($request, [
            'state' => $state, 'call_id' => (string) $call->id, 'direction' => $call->direction,
            // True once the call server has started recording this call, so the screen only offers pause and resume when they apply.
            'recording' => $answered !== null && DB::table('recording_metadata')->where('organization_id', $organization)->where('call_id', $call->id)->exists(),
            'connected_seconds' => $answered === null ? null : max(0, (int) Carbon::parse($answered)->diffInSeconds(now(), false)),
        ])->header('Cache-Control', 'no-store');
    }

    public function targets(SoftphoneRequest $request, int $organization, SoftphoneExtension $extensions): JsonResponse
    {
        DirectoryAccess::scope($request->user(), $organization, 'useSoftphone');
        $mine = (string) ($extensions->resolve($organization, $request->user())?->fields['number'] ?? '');

        $everyone = $extensions->directory($organization);
        // A validator is not offered agents or Super Admins to transfer to.
        if (\App\Modules\Agents\Validators::is($organization, (int) $request->user()->getKey())) {
            $hidden = \App\Modules\Agents\Validators::hiddenExtensions($organization);
            $everyone = array_values(array_filter($everyone, fn (array $row): bool => ! in_array((string) $row['number'], $hidden, true)));
        }

        // The Transfer page names the campaign or user group this member transfers to: only its people are offered, and no workspace queue.
        $restricted = \App\Modules\Campaigns\TransferRouting::allowedExtensions($organization, (int) $request->user()->getKey()) !== null;
        $everyone = \App\Modules\Campaigns\TransferRouting::filter($organization, (int) $request->user()->getKey(), $everyone);

        return ApiResponse::success($request, [
            // The campaign or user group this member transfers to, and its agent who has been Ready the longest (the one a campaign transfer rings).
            'campaign' => \App\Modules\Campaigns\TransferRouting::campaign($organization, (int) $request->user()->getKey(), $extensions, $extensions->directory($organization), $mine),
            // Named numbers set on the Transfer page ("Add transfer") and the Presets screen for the member's user group or campaign: picked by name, sent as an outside transfer. A preset with Hide number = N also shows its number.
            'contacts' => array_map(fn (array $row): array => ['id' => $row['id'], 'name' => $row['name']] + ($row['hide'] ? [] : ['number' => $row['number']]), \App\Modules\Campaigns\CampaignTransferContactController::forMember($organization, (int) $request->user()->getKey())),
            'extensions' => $this->withPresence($organization, $extensions, array_values(array_filter($everyone, fn (array $row): bool => $row['number'] !== $mine))),
            // One queue per workspace: callers wait in it, with music, until an agent who is not on another call is free.
            // and the in-groups the member's campaign allows (Allowed Transfer Groups, the Default Transfer Group first): a LOCAL CLOSER transfer.
            'queues' => array_merge(array_map(fn (array $group): array => ['id' => $group['id'], 'name' => $group['name']], \App\Modules\Inbound\InGroupQueues::allowedFor($request->user(), $organization)),
                $everyone === [] || $restricted ? [] : [['id' => SoftphoneControlController::queueName($organization), 'name' => 'Support queue']]),
            // The bot an agent may send an outbound call's customer to (the Bots screen: "outbound call transfer").
            'bot' => ($bot = \App\Modules\Voice\VoiceBots::transferBotFor($organization, (int) $request->user()->getKey())) === null ? null : ['name' => $bot['name']],
        ]);
    }

    /** The extension a campaign transfer goes to: the agent of the member's transfer campaign who has been Ready the longest. */
    public static function campaignAgent(\Illuminate\Http\Request $request, int $organization, SoftphoneExtension $extensions, string $mine): string
    {
        $campaign = \App\Modules\Campaigns\TransferRouting::campaign($organization, (int) $request->user()->getKey(), $extensions, $extensions->directory($organization), $mine);
        abort_if($campaign === null, 422, 'No transfer campaign is set for you on the Transfer page.');
        abort_if($campaign['next'] === null, 422, 'No agent of '.$campaign['name'].' is free right now. Try again in a moment.');

        return $campaign['next']['number'];
    }

    /**
     * @param list<array{number: string, name: string}> $rows
     * @return list<array{number: string, name: string, status: string, available: bool}>
     */
    private function withPresence(int $organization, SoftphoneExtension $extensions, array $rows): array
    {
        $status = $extensions->presence($organization, array_column($rows, 'number'));

        return array_map(fn (array $row): array => [...$row, 'status' => $status[$row['number']] ?? 'offline', 'available' => ($status[$row['number']] ?? 'offline') === 'available'], $rows);
    }

    public function transfer(SoftphoneTransferRequest $request, int $organization, SoftphoneExtension $extensions, CallProvider $provider, CallEventBroadcaster $stream, SoftphoneCallLookup $calls): JsonResponse
    {
        abort_unless(app(\App\Modules\Campaigns\CampaignSettings::class)->allows($request->user(), $organization, 'transfers'), 403, 'Transfers are turned off for your account.');
        DirectoryAccess::scope($request->user(), $organization, 'useSoftphone');
        app(\App\Modules\Agents\AgentDialerPolicy::class)->authorize(app(\App\Modules\Agents\AgentDialerPolicy::class)->state($organization, $request->user()), 'transfer');
        $line = $extensions->resolve($organization, $request->user());
        abort_if($line === null, 422, 'No active softphone extension is assigned to you.');
        $number = $request->validated('number');
        $contact = self::contact($request, $organization);
        $number = $contact['number'] ?? $number;
        // One of this workspace's own numbers that rings an extension: the call goes straight to that extension, not out to the carrier and back in.
        $own = $number === null ? null : OwnNumbers::extensionFor($organization, (string) $number);
        abort_if($own !== null && $own === (string) $line->fields['number'], 422, 'That number rings your own extension.');
        if ($own !== null) {
            $number = null;
        }
        if ($number !== null) {
            // An outside number: the customer leaves the agent and the carrier trunk rings that number.
            $outside = app(OutsideTransfer::class)->prepare($request->user(), $organization, $line, (string) $number);
            $operation = 'transfer-out';
            $target = ['number' => $outside['destination']];
            $input = $outside;
        } else {
            $extension = $own ?? ($request->boolean('campaign') ? $this->campaignAgent($request, $organization, $extensions, (string) $line->fields['number']) : (string) $request->validated('extension'));
            $known = collect(\App\Modules\Campaigns\TransferRouting::filter($organization, (int) $request->user()->getKey(), $extensions->directory($organization)))->pluck('number')->all();
            if (\App\Modules\Agents\Validators::is($organization, (int) $request->user()->getKey())) {
                $known = array_values(array_diff($known, \App\Modules\Agents\Validators::hiddenExtensions($organization)));
            }
            abort_unless(in_array($extension, $known, true) && $extension !== (string) $line->fields['number'], 422, 'Choose another extension in this workspace.');
            $status = $extensions->presence($organization, [$extension])[$extension] ?? 'offline';
            abort_unless($status === 'available', 422, match ($status) {
                'on_call' => 'Extension '.$extension.' is on another call. Try again when it is free.',
                'paused' => 'Extension '.$extension.' is paused.',
                default => 'Extension '.$extension.' is offline.',
            });
            $operation = 'transfer';
            $target = ['extension' => $extension];
            $input = $target;
        }

        $call = $calls->active($organization, SoftphoneExtension::browserEndpoint($line, $request->user()));
        $channel = $call === null ? null : $calls->customerChannel((int) $call->id);
        $input += ['channel' => (string) $channel];
        if ($operation === 'transfer-out') {
            $input = OutsideTransfer::showingCustomer($input, $call->customer_number ?? null) + $input;
        }
        if ($operation === 'transfer' && ! empty($call->customer_number)) {
            $input['customer_number'] = (string) $call->customer_number;   // the extension that gets the call sees the customer's number
        }
        $live = $channel !== null && $provider->supports($operation);
        try {
            $outcome = $live ? $provider->perform($organization, $operation, $input) : (new MockCallProvider())->perform($organization, $operation, $input);
        } catch (RuntimeException) {
            abort(409, 'The call server did not accept the transfer.');
        }
        $id = DB::table('call_control_actions')->insertGetId([
            'organization_id' => $organization, 'call_id' => null, 'operation' => $operation, 'mode' => $outcome['mode'],
            'parameters' => json_encode($target + ($request->boolean('campaign') ? ['campaign' => true] : []) + ['source' => 'softphone', 'user_id' => $request->user()->getKey()], JSON_THROW_ON_ERROR),
            'key_id' => null, 'created_at' => now(),
        ]);
        $stream->publish($organization, ['operation' => $operation, 'action_id' => $id, 'call_id' => null, 'correlation_id' => null, 'at' => now()->utc()->toISOString()]);

        // A named number is answered with its name only: the agent's screen never receives the number.
        return ApiResponse::success($request, ['id' => $id, 'mode' => $outcome['mode'], 'dispatched' => $outcome['dispatched']] + ($contact === null ? $target : ['contact' => $contact['name']]));
    }

    /** @return array{id: int, name: string, number: string}|null The named transfer number the request chose, if any; 422 when it is not one of the member's. */
    public static function contact(\Illuminate\Http\Request $request, int $organization): ?array
    {
        $id = $request->input('contact');
        if ($id === null) {
            return null;
        }
        $row = \App\Modules\Campaigns\CampaignTransferContactController::numberFor($organization, (int) $request->user()->getKey(), (int) $id);
        abort_if($row === null, 422, 'Choose one of your transfer numbers.');

        return $row;
    }
}
