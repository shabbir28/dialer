<?php

declare(strict_types=1);

namespace App\Modules\Monitoring;

use App\Modules\Agents\SoftphoneExtension;
use App\Modules\Foundation\Http\ApiResponse;
use App\Modules\Identity\User;
use App\Modules\Identity\UserAdmin;
use App\Modules\Organizations\DirectoryAccess;
use App\Modules\Provider\CallProvider;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Emergency logout of one agent from the live monitor. It ends every session and token of the agent (the same rule as
 * "end sessions" on the user page, so who may do it is decided by the same policy), then hangs up what the agent's
 * extension is doing and clears the agent's live status, so the agent leaves the monitor at once and cannot carry on.
 */
final class MonitorLogoutController
{
    /** Cache key prefix, by session id, of the note shown on the sign-in page after an emergency logout. */
    public const NOTICE = 'forced_logout.';

    public function __invoke(Request $request, int $organization, int $user, UserAdmin $admin, SoftphoneExtension $extensions, CallProvider $provider): JsonResponse
    {
        $viewer = $request->user();
        DirectoryAccess::scope($viewer, $organization);
        abort_if($user === (int) $viewer->getKey(), 422, 'You cannot log yourself out from the monitor.');
        abort_unless(DB::table('organization_memberships')->where('organization_id', $organization)->where('user_id', $user)->exists(), 404);

        $agent = User::query()->whereKey($user)->first();
        abort_if($agent === null, 404);
        $line = $extensions->resolve($organization, $agent);

        // The browsers being signed out are told who did it, the next time they ask for anything.
        $sessions = DB::table('sessions')->where('user_id', $user)->pluck('id');

        // Authorizes (403/404) and ends the sessions, tokens and API keys; nothing below runs when that is refused.
        $admin->change($request, $user, 'revokeSessions');

        $by = $viewer->isSuperAdmin() ? 'A Super Admin' : ($viewer->hasPermission(User::CAMPAIGN_ADMIN_PERMISSION, $organization) ? 'A Campaign Admin' : 'A supervisor');
        foreach ($sessions as $id) {
            Cache::put(self::NOTICE.$id, ['message' => $by.' logged you out.', 'at' => now()->toIso8601String()], 600);
        }

        DB::table('organization_memberships')->where('organization_id', $organization)->where('user_id', $user)->update([
            'agent_paused' => false, 'agent_pause_code' => null, 'agent_status_at' => now(),
            'agent_call_state' => null, 'agent_call_state_at' => null, 'agent_call_seen_at' => null,
        ]);

        $hungUp = 0;
        if ($line !== null && $provider->supports('queue-hangup')) {
            $names = array_unique([(string) $line->fields['number'], SoftphoneExtension::browserEndpoint($line, $agent)]);
            $legs = DB::table('call_legs')->whereNull('ended_at')->where('started_at', '>=', now()->subHours(6))->where('leg_ref', 'like', 'PJSIP/%')
                ->orderByDesc('started_at')->limit(200)->pluck('leg_ref');
            foreach ($legs as $leg) {
                foreach ($names as $name) {
                    if (preg_match('/^PJSIP\/'.preg_quote($name, '/').'-[0-9a-f]{8}$/D', (string) $leg) !== 1) {
                        continue;
                    }
                    try {
                        $provider->perform($organization, 'queue-hangup', ['channel' => (string) $leg]);
                        $hungUp++;
                    } catch (Throwable) {
                        // The agent is logged out either way; a channel that cannot be reached ends with its call.
                    }
                }
            }
        }

        return ApiResponse::success($request, ['logged_out' => true, 'agent' => $agent->name, 'hung_up' => $hungUp]);
    }
}
