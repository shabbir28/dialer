<?php

declare(strict_types=1);

namespace App\Modules\VicidialApi;

use App\Modules\Agents\AgentDialerPolicy;
use App\Modules\Identity\User;
use App\Modules\Monitoring\MonitorLogoutController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Agent API functions (agc/api.php of VICIdial): one signed-in agent is addressed by agent_user (the agent's email address or user id).
 * These functions act on the agent's presence and session. Functions that drive the agent's softphone call (dial, hang up, transfer, record)
 * are not offered: the softphone keeps its own call state in the browser, so an outside request cannot move a live call safely.
 */
final class AgentFunctions
{
    /** function => [minimum user level, permission, writes] */
    public const REGISTRY = [
        'version' => [0, null, false],
        'external_pause' => [1, null, true],
        'pause_code' => [1, null, true],
        'logout' => [1, null, true],
        'calls_in_queue_count' => [1, null, false],
    ];

    public function __construct(private readonly Request $request) {}

    public function version(ApiCall $call): string
    {
        return 'VERSION: 1.0-dialvora|BUILD: '.config('app.version', '2026-12-29').'|DATE: '.now()->toDateString().'|EPOCH: '.now()->timestamp;
    }

    /** The agent: a member of the caller's organization that has an open session. */
    private function agent(ApiCall $call): User
    {
        $login = $call->need('agent_user', 1, 120);
        $user = User::query()->whereNull('deleted_at')->where(fn ($q) => ctype_digit($login) ? $q->where('id', (int) $login) : $q->whereRaw('lower(email) = ?', [strtolower($login)]))
            ->whereExists(fn ($m) => $m->selectRaw('1')->from('organization_memberships')->whereColumn('user_id', 'users.id')->where('organization_id', $call->organization()))->first();
        if ($user === null) {
            throw $call->fail('NO USER FOUND', $call->get('agent_user'));
        }
        $loggedIn = DB::table('sessions')->where('user_id', $user->id)->where('last_activity', '>', now()->subMinutes(3)->timestamp)->exists();
        if (! $loggedIn) {
            throw $call->fail('agent_user IS NOT LOGGED IN', $call->get('agent_user'));
        }

        return $user;
    }

    private function pause(ApiCall $call, bool $paused, ?string $code): void
    {
        $agent = $this->agent($call);
        try {
            app(AgentDialerPolicy::class)->setPaused($call->organization(), $agent, $paused, $code);
        } catch (\Illuminate\Validation\ValidationException $invalid) {
            throw $call->fail('PAUSE CODE IS NOT ALLOWED', $call->get('agent_user').'|'.($code ?? ''));
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException) {
            throw $call->fail('THE AGENT CANNOT CHANGE PAUSE NOW', $call->get('agent_user'));
        }
    }

    public function external_pause(ApiCall $call): string
    {
        $value = strtoupper($call->need('value', 5, 6));
        if (! in_array($value, ['PAUSE', 'RESUME'], true)) {
            throw $call->fail('value MUST BE PAUSE OR RESUME', $call->get('value'));
        }
        $this->pause($call, $value === 'PAUSE', null);

        return $call->done('function set', $value.'|'.now()->timestamp.'|'.$call->get('agent_user'));
    }

    public function pause_code(ApiCall $call): string
    {
        $code = strtoupper($call->need('value', 1, 6));
        $agent = $this->agent($call);
        $paused = (bool) DB::table('organization_memberships')->where('organization_id', $call->organization())->where('user_id', $agent->id)->value('agent_paused');
        if (! $paused) {
            throw $call->fail('THE AGENT MUST BE PAUSED', $call->get('agent_user'));
        }
        $this->pause($call, true, $code);

        return $call->done('function sent', $call->get('agent_user'));
    }

    public function logout(ApiCall $call): string
    {
        if (strtoupper($call->need('value', 6, 6)) !== 'LOGOUT') {
            throw $call->fail('value MUST BE LOGOUT', $call->get('value'));
        }
        $agent = $this->agent($call);
        $sessions = DB::table('sessions')->where('user_id', $agent->id)->pluck('id');
        DB::transaction(function () use ($agent, $call): void {
            DB::table('users')->where('id', $agent->id)->increment('session_version');
            DB::table('sessions')->where('user_id', $agent->id)->delete();
            DB::table('personal_access_tokens')->where('tokenable_id', $agent->id)->where('tokenable_type', User::class)->delete();
            DB::table('organization_memberships')->where('organization_id', $call->organization())->where('user_id', $agent->id)->update([
                'agent_paused' => false, 'agent_pause_code' => null, 'agent_status_at' => now(), 'agent_call_state' => null, 'agent_call_state_at' => null, 'agent_call_seen_at' => null,
            ]);
        });
        foreach ($sessions as $id) {
            Cache::put(MonitorLogoutController::NOTICE.$id, ['message' => 'An integration (API) logged you out.', 'at' => now()->toIso8601String()], 600);
        }

        return $call->done('function set', 'LOGOUT|'.now()->timestamp.'|'.$call->get('agent_user'));
    }

    public function calls_in_queue_count(ApiCall $call): string
    {
        $count = DB::table('call_records')->where('organization_id', $call->organization())->where('direction', 'inbound')->where('state', 'active')
            ->whereNotNull('queue_code')->where('started_at', '>=', now()->subHours(2))->count();

        return 'SUCCESS: calls_in_queue_count - '.$count;
    }
}
