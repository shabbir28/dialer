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
    /** Recent calls only: older legs are leftovers that were never reported as finished. */
    private const WINDOW_MINUTES = 15;

    public function state(SoftphoneLiveRequest $request, int $organization, SoftphoneExtension $extensions): JsonResponse
    {
        DirectoryAccess::scope($request->user(), $organization, 'useSoftphone');
        $line = $extensions->resolve($organization, $request->user());
        $call = $line === null ? null : $this->myCall($organization, SoftphoneExtension::browserEndpoint($line, $request->user()), $request->validated('since'));
        if ($call === null) {
            return ApiResponse::success($request, ['state' => 'none', 'call_id' => null, 'connected_seconds' => null])->header('Cache-Control', 'no-store');
        }
        $answered = DB::table('call_legs')->where('call_id', $call->id)->whereNotNull('answered_at')->whereNull('ended_at')->min('answered_at');
        $state = ($call->state !== 'active' || $call->leg_ended !== null) ? 'ended' : ($answered !== null ? 'connected' : 'ringing');

        return ApiResponse::success($request, [
            'state' => $state, 'call_id' => (string) $call->id, 'direction' => $call->direction,
            'connected_seconds' => $answered === null ? null : max(0, (int) Carbon::parse($answered)->diffInSeconds(now(), false)),
        ])->header('Cache-Control', 'no-store');
    }

    public function targets(SoftphoneRequest $request, int $organization, SoftphoneExtension $extensions): JsonResponse
    {
        DirectoryAccess::scope($request->user(), $organization, 'useSoftphone');
        $mine = (string) ($extensions->resolve($organization, $request->user())?->fields['number'] ?? '');

        return ApiResponse::success($request, ['extensions' => array_values(array_filter($extensions->directory($organization), fn (array $row): bool => $row['number'] !== $mine))]);
    }

    public function transfer(SoftphoneTransferRequest $request, int $organization, SoftphoneExtension $extensions, CallProvider $provider, CallEventBroadcaster $stream): JsonResponse
    {
        DirectoryAccess::scope($request->user(), $organization, 'useSoftphone');
        $line = $extensions->resolve($organization, $request->user());
        abort_if($line === null, 422, 'No active softphone extension is assigned to you.');
        $target = (string) $request->validated('extension');
        $known = collect($extensions->directory($organization))->pluck('number')->all();
        abort_unless(in_array($target, $known, true) && $target !== (string) $line->fields['number'], 422, 'Choose another extension in this workspace.');

        $channel = null;
        $call = $this->myCall($organization, SoftphoneExtension::browserEndpoint($line, $request->user()));
        if ($call !== null && $call->state === 'active' && $call->leg_ended === null) {
            $legs = DB::table('call_legs')->where('call_id', $call->id)->whereNull('ended_at')->whereNotNull('answered_at')->pluck('leg_ref');
            $channel = $legs->first(fn (string $leg): bool => preg_match('/^PJSIP\/[A-Za-z_]+[A-Za-z0-9_]*-[0-9a-f]+$/D', $leg) === 1 && ! preg_match('/^PJSIP\/[0-9]+-/', $leg));
        }
        $input = ['extension' => $target, 'channel' => (string) $channel];
        $live = $channel !== null && $provider->supports('transfer');
        try {
            $outcome = $live ? $provider->perform($organization, 'transfer', $input) : (new MockCallProvider())->perform($organization, 'transfer', $input);
        } catch (RuntimeException) {
            abort(409, 'The call server did not accept the transfer.');
        }
        $id = DB::table('call_control_actions')->insertGetId([
            'organization_id' => $organization, 'call_id' => null, 'operation' => 'transfer', 'mode' => $outcome['mode'],
            'parameters' => json_encode(['extension' => $target, 'source' => 'softphone', 'user_id' => $request->user()->getKey()], JSON_THROW_ON_ERROR),
            'key_id' => null, 'created_at' => now(),
        ]);
        $stream->publish($organization, ['operation' => 'transfer', 'action_id' => $id, 'call_id' => null, 'correlation_id' => null, 'at' => now()->utc()->toISOString()]);

        return ApiResponse::success($request, ['id' => $id, 'mode' => $outcome['mode'], 'dispatched' => $outcome['dispatched'], 'extension' => $target]);
    }

    private function myCall(int $organization, string $endpoint, ?string $since = null): ?object
    {
        return DB::table('call_legs as l')->join('call_records as c', 'c.id', '=', 'l.call_id')
            ->where('c.organization_id', $organization)->where('c.last_event_at', '>', now()->subMinutes(self::WINDOW_MINUTES))
            ->when($since !== null, fn ($query) => $query->where('c.started_at', '>=', Carbon::parse($since)))
            ->where('l.leg_ref', 'like', 'PJSIP/'.$endpoint.'-%')->orderByDesc('c.id')->first(['c.id', 'c.state', 'c.direction', 'l.ended_at as leg_ended']);
    }
}
