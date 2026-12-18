<?php

declare(strict_types=1);

namespace App\Modules\Voice;

use App\Modules\Foundation\Http\ApiResponse;
use App\Modules\Organizations\IpAccess;
use App\Modules\Provider\CallProvider;
use App\Modules\SystemAdmin\IpAccessPolicy;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * The bot tells the application it is done talking: "the customer of this number wants an agent". The customer's call is then moved
 * from the bot into the workspace queue, which rings the free Active agent. The bot is known by its token and by the IP it calls from.
 */
final class BotHandoverController
{
    public function __construct(private readonly CallProvider $provider) {}

    public function __invoke(VoiceBotRequest $request): JsonResponse
    {
        $token = (string) $request->bearerToken();
        $bot = $token === '' ? null : DB::table('voice_bots')->where('token_hash', hash('sha256', $token))->first(['id', 'organization_id', 'ip', 'active', 'did']);
        if ($bot === null) {
            return ApiResponse::error($request, 401, 'bot_unauthorized', 'The bot token is not valid.');
        }
        $peer = IpAccessPolicy::peer($request);
        if ($peer === null || ! IpAccess::matches(VoiceBots::normalizeAddress((string) $bot->ip), $peer)) {
            Log::warning('bot.handover_refused', ['bot' => (int) $bot->id, 'reason' => 'ip']);

            return ApiResponse::error($request, 403, 'bot_ip_not_allowed', 'This address is not allowed for the bot.');
        }
        if (! $bot->active) {
            return ApiResponse::error($request, 409, 'bot_off', 'The bot is switched off.');
        }
        $organization = (int) $bot->organization_id;
        $channel = $this->customerChannel($organization, (string) $request->validated('number'));
        if ($channel === null) {
            return ApiResponse::error($request, 404, 'no_active_call', 'No answered call of this number is with the bot.');
        }
        try {
            $this->provider->perform($organization, 'queue-transfer', ['channel' => $channel, 'queue' => 'org'.$organization.'support']);
        } catch (RuntimeException) {
            return ApiResponse::error($request, 409, 'handover_failed', 'The call server did not accept the hand-over.');
        }
        Log::info('bot.handover', ['organization' => $organization, 'bot' => (int) $bot->id]);

        return ApiResponse::success($request, ['handed_over' => true, 'queue' => 'org'.$organization.'support']);
    }

    /** The carrier-side channel of the newest answered call to this number that is still up. */
    private function customerChannel(int $organization, string $number): ?string
    {
        $tail = substr($number, -10);
        $legs = DB::table('call_records as c')->join('call_legs as l', 'l.call_id', '=', 'c.id')->where('c.organization_id', $organization)->where('c.state', 'active')
            ->where('c.customer_number', 'like', '%'.$tail)->whereNull('l.ended_at')->whereNotNull('l.answered_at')->orderByDesc('c.id')->limit(20)->pluck('l.leg_ref');

        return $legs->first(fn (string $leg): bool => preg_match('/^PJSIP\/connectivo-[0-9a-f]{8}$/D', $leg) === 1);
    }
}
