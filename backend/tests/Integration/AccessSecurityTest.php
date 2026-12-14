<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Modules\Identity\User;
use App\Modules\Identity\UserPolicy;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class AccessSecurityTest extends WorkspaceTestCase
{
    private function person(string $role): User
    {
        return User::create(['email' => Str::uuid().'@example.test', 'name' => 'Synthetic '.$role, 'password' => Str::random(30), 'platform_role' => $role])->refresh();
    }

    private function handle(string $sessionId): string
    {
        return substr(hash_hmac('sha256', $sessionId, (string) config('app.key')), 0, 24);
    }

    private function seedSession(User $user, string $suffix, int $age = 60): string
    {
        $id = Str::random(36).$suffix;
        DB::table('sessions')->insert(['id' => $id, 'user_id' => $user->id, 'ip_address' => '203.0.113.5',
            'user_agent' => 'Mozilla/5.0 (Windows NT 10.0) Chrome/120.0 Safari/537.36', 'payload' => '', 'last_activity' => now()->subSeconds($age)->timestamp]);

        return $id;
    }

    public function test_suspending_revokes_api_keys_and_blocks_an_open_session(): void
    {
        [$super, $organization] = $this->member('owner', 'admin');
        $agent = $this->person('agent');
        DB::table('personal_access_tokens')->insert(['tokenable_type' => User::class, 'tokenable_id' => $agent->id, 'organization_id' => $organization->id,
            'name' => 'Synthetic key', 'token' => hash('sha256', Str::random(40)), 'abilities' => '["integration.summary.read"]', 'expires_at' => now()->addDay()]);
        $this->asMember($super);
        $this->postJson('/api/v1/identity/users/'.$agent->id.'/suspend')->assertOk();
        self::assertSame(0, DB::table('personal_access_tokens')->where('tokenable_id', $agent->id)->count());
        // A session that survived (for example one opened on another node) is refused for a suspended account.
        $resumed = $this->person('agent');
        DB::table('users')->where('id', $resumed->id)->update(['suspended_at' => now()]);
        $this->asMember($resumed->refresh());
        $this->getJson('/api/v1/auth/me')->assertUnauthorized();
    }

    public function test_people_see_and_end_their_own_sessions_but_not_other_peoples(): void
    {
        $agent = $this->person('agent');
        $other = $this->person('agent');
        $first = $this->seedSession($agent, 'a');
        $second = $this->seedSession($agent, 'b', 120);
        $this->seedSession($agent, 'old', 99999); // expired: not listed
        $foreign = $this->seedSession($other, 'c');
        $this->asMember($agent);
        $rows = $this->getJson('/api/v1/auth/sessions')->assertOk()->assertJsonCount(2, 'data')->json('data');
        self::assertSame('Chrome on Windows', $rows[0]['device']);
        self::assertStringNotContainsString($first, json_encode($rows));
        $this->deleteJson('/api/v1/auth/sessions/'.$this->handle($foreign))->assertNotFound(); // another person's session
        $this->deleteJson('/api/v1/auth/sessions/'.$this->handle($second))->assertOk();
        self::assertSame(0, DB::table('sessions')->where('id', $second)->count());
        self::assertSame(1, DB::table('sessions')->where('id', $foreign)->count());
        $this->postJson('/api/v1/auth/sessions/revoke-others')->assertOk();
        self::assertSame(0, DB::table('sessions')->where('id', $first)->count());
        self::assertSame(1, DB::table('sessions')->where('id', $foreign)->count());
        self::assertSame(2, DB::table('identity_audit_events')->whereIn('action', ['identity.session.ended', 'identity.session.others_ended'])->count());
    }

    public function test_only_an_authorised_administrator_lists_or_ends_another_users_sessions(): void
    {
        [$super] = $this->member('owner', 'admin');
        $agent = $this->person('agent');
        $peer = $this->person('agent');
        $id = $this->seedSession($agent, 'a');
        $this->asMember($peer);
        $this->getJson('/api/v1/identity/users/'.$agent->id.'/sessions')->assertStatus(404); // not visible to an agent
        $this->deleteJson('/api/v1/identity/users/'.$agent->id.'/sessions/'.$this->handle($id))->assertStatus(404);
        self::assertSame(1, DB::table('sessions')->where('id', $id)->count());
        $this->asMember($super);
        $this->getJson('/api/v1/identity/users/'.$agent->id.'/sessions')->assertOk()->assertJsonCount(1, 'data');
        $this->deleteJson('/api/v1/identity/users/'.$agent->id.'/sessions/'.$this->handle($id))->assertOk();
        self::assertSame(0, DB::table('sessions')->where('id', $id)->count());
        $this->deleteJson('/api/v1/identity/users/'.$agent->id.'/sessions/'.str_repeat('a', 24))->assertNotFound();
    }

    public function test_role_and_level_changes_are_audited_with_before_and_after_values(): void
    {
        [$super] = $this->member('owner', 'admin');
        $agent = $this->person('agent');
        $this->asMember($super);
        $this->patchJson('/api/v1/identity/users/'.$agent->id, ['level' => 4])->assertOk();
        $this->patchJson('/api/v1/identity/users/'.$agent->id, ['role' => 'admin'])->assertOk();
        $details = DB::table('identity_audit_events')->where('resource_id', (string) $agent->id)->whereIn('action', ['identity.user.level.changed', 'identity.user.role.changed'])
            ->orderBy('id')->pluck('details', 'action')->map(fn ($json) => json_decode($json, true))->all();
        self::assertSame(['from' => '1', 'to' => '4'], $details['identity.user.level.changed']);
        self::assertSame(['from' => 'agent', 'to' => 'operator'], $details['identity.user.role.changed']);
        $audit = $this->getJson('/api/v1/identity/audit')->assertOk()->json('data');
        self::assertContains(['from' => 'agent', 'to' => 'operator'], array_column($audit, 'details'));
    }

    public function test_only_a_super_admin_may_hand_out_the_super_admin_role(): void
    {
        $policy = new UserPolicy();
        self::assertFalse($policy->createWithRole($this->person('operator'), 'super_admin'));
        self::assertFalse($policy->createWithRole($this->person('agent'), 'super_admin'));
        self::assertTrue($policy->createWithRole($this->person('admin'), 'super_admin'));
        [$super] = $this->member('owner', 'admin');
        $second = $this->person('admin');
        $this->asMember($super);
        // A Super Admin may demote another one while another remains; nobody can demote themselves.
        $this->patchJson('/api/v1/identity/users/'.$super->id, ['role' => 'admin'])->assertForbidden();
        $this->patchJson('/api/v1/identity/users/'.$second->id, ['role' => 'admin'])->assertOk();
        self::assertSame('operator', $second->refresh()->platform_role);
    }
}
