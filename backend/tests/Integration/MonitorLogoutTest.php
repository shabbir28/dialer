<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Modules\Identity\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class MonitorLogoutTest extends WorkspaceTestCase
{
    private function person($org, string $platformRole, string $name): User
    {
        $user = User::create(['name' => $name, 'email' => Str::uuid().'@example.test', 'password' => Str::random(40), 'platform_role' => $platformRole])->refresh();
        DB::table('organization_memberships')->insert(['organization_id' => $org->id, 'user_id' => $user->id, 'role' => 'viewer']);

        return $user;
    }

    private function url(int $org, int $user): string
    {
        return '/api/v1/organizations/'.$org.'/monitoring/agents/'.$user.'/logout';
    }

    public function test_an_administrator_logs_an_agent_out_at_once_and_the_agent_status_is_cleared(): void
    {
        [$owner, $org] = $this->member();
        $agent = $this->person($org, 'agent', 'Ali');
        DB::table('organization_memberships')->where('organization_id', $org->id)->where('user_id', $agent->id)->update(['agent_paused' => true, 'agent_call_state' => 'connected', 'agent_call_seen_at' => now()]);
        $before = (int) $agent->session_version;
        $this->asMember($owner);

        $this->postJson($this->url($org->id, $agent->id))->assertOk()->assertJsonPath('data.logged_out', true)->assertJsonPath('data.agent', 'Ali');

        $this->assertSame($before + 1, (int) $agent->refresh()->session_version);
        $this->assertDatabaseHas('organization_memberships', ['user_id' => $agent->id, 'agent_paused' => false, 'agent_call_state' => null]);
        $this->assertDatabaseHas('identity_audit_events', ['action' => 'identity.sessions.revoked', 'resource_id' => (string) $agent->id]);
    }

    public function test_an_agent_cannot_log_out_a_colleague_or_themselves_and_unknown_people_are_not_found(): void
    {
        [$owner, $org] = $this->member();
        $one = $this->person($org, 'agent', 'One');
        $two = $this->person($org, 'agent', 'Two');
        $this->asMember($one);
        $this->postJson($this->url($org->id, $two->id))->assertForbidden();
        $this->postJson($this->url($org->id, $one->id))->assertForbidden();
        $this->asMember($owner);
        $this->postJson($this->url($org->id, $owner->id))->assertUnprocessable();
        $this->postJson($this->url($org->id, 999999))->assertNotFound();
    }

    public function test_the_signed_out_browser_is_told_who_logged_it_out(): void
    {
        [$owner, $org] = $this->member();
        $agent = $this->person($org, 'agent', 'Ali');
        $sid = Str::random(40);
        DB::table('sessions')->insert(['id' => $sid, 'user_id' => $agent->id, 'payload' => '', 'last_activity' => time()]);
        $this->asMember($owner);
        $this->postJson($this->url($org->id, $agent->id))->assertOk();

        // The browser still holds its old session id; the 401 it gets next carries the note.
        $asked = function (string $id): array {
            $request = \Illuminate\Http\Request::create('/api/v1/auth/me', 'GET');
            $store = app('session')->driver();
            $store->setId($id);
            $request->setLaravelSession($store);

            return json_decode(\App\Modules\Foundation\Http\ApiErrors::render(new \Illuminate\Auth\AuthenticationException(), $request)->getContent(), true)['error'];
        };
        $this->assertSame(['code' => 'signed_out_by_admin', 'message' => 'A Super Admin logged you out.'], $asked($sid));
        $this->assertSame('unauthenticated', $asked(Str::random(40))['code']);
    }
}
