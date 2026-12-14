<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Modules\Identity\PlatformRole;
use App\Modules\Identity\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class CustomRolePermissionsTest extends WorkspaceTestCase
{
    private function role(array $permissions = []): PlatformRole
    {
        $role = PlatformRole::create(['name' => 'Desk '.Str::random(6), 'name_key' => Str::random(12)]);
        $role->permissions = $permissions;
        $role->save();

        return $role;
    }

    private function holder(PlatformRole $role, string $tag = 'cust'): User
    {
        return User::create(['email' => $tag.'-'.Str::random(6).'@example.test', 'name' => 'Synthetic '.$tag, 'password' => Str::random(30),
            'platform_role' => 'custom', 'platform_role_id' => $role->getKey()])->refresh();
    }

    public function test_a_role_manager_picks_permissions_from_the_catalog_and_they_reach_the_holders(): void
    {
        [$super] = $this->member('owner', 'admin');
        $this->asMember($super);
        $catalog = collect($this->getJson('/api/v1/identity/permissions')->assertOk()->json('data'))->pluck('key');
        self::assertTrue($catalog->contains('identity.users.suspend'));
        self::assertTrue($catalog->contains('reports.read'));
        foreach (['identity.users.manage', 'identity.roles.manage', 'settings.manage', 'system.manage', 'security.manage', 'billing.manage', 'organizations.create'] as $never) {
            self::assertFalse($catalog->contains($never), $never.' must not be grantable');
        }

        $code = $this->postJson('/api/v1/identity/roles', ['name' => 'Reporting desk', 'permissions' => ['reports.read', 'leads.read']])->assertCreated()
            ->assertJsonPath('data.permissions', ['leads.read', 'reports.read'])->json('data.role');
        $this->postJson('/api/v1/identity/roles', ['name' => 'Sneaky', 'permissions' => ['identity.users.manage']])->assertUnprocessable();
        $this->postJson('/api/v1/identity/roles', ['name' => 'Sneaky two', 'permissions' => ['nonsense.read']])->assertUnprocessable();
        $this->postJson('/api/v1/identity/roles', ['name' => 'Plain'])->assertCreated()->assertJsonPath('data.permissions', []);

        $role = PlatformRole::findOrFail((int) substr($code, 7));
        $holder = $this->holder($role);
        $this->asMember($holder);
        $permissions = $this->getJson('/api/v1/auth/me')->assertOk()->json('data.permissions');
        self::assertEqualsCanonicalizing(['softphone.read', 'leads.read', 'reports.read'], $permissions);

        // Changing the role changes the holder at once, and the change is audited with before and after.
        $this->asMember($super);
        $this->patchJson('/api/v1/identity/roles/'.$role->id, ['name' => 'Reporting desk', 'expected_name' => 'Reporting desk', 'permissions' => ['reports.read', 'campaigns.read']])->assertOk();
        $this->asMember($holder->refresh());
        self::assertEqualsCanonicalizing(['softphone.read', 'campaigns.read', 'reports.read'], $this->getJson('/api/v1/auth/me')->json('data.permissions'));
        $event = DB::table('identity_audit_events')->where('action', 'identity.role.permissions.changed')->where('resource_id', (string) $role->id)->orderByDesc('id')->first();
        self::assertSame(['from' => 'leads.read', 'to' => 'campaigns.read'], json_decode($event->details, true));
    }

    public function test_existing_roles_stay_softphone_only_and_stale_grants_are_ignored(): void
    {
        $plain = $this->role();
        self::assertSame(['softphone.read'], $this->holder($plain)->permissions());
        // A stored permission that is no longer in the catalog is ignored rather than honoured.
        $stale = $this->role(['identity.users.manage', 'reports.read']);
        self::assertEqualsCanonicalizing(['softphone.read', 'reports.read'], $this->holder($stale)->permissions());
    }

    public function test_a_role_with_only_the_suspend_permission_can_suspend_people_below_it_and_nothing_more(): void
    {
        [$super, $organization] = $this->member('owner', 'admin');
        $role = $this->role(['identity.users.read', 'identity.users.suspend']);
        $moderator = $this->holder($role, 'mod');
        $agent = User::create(['email' => 'tgt-'.Str::random(6).'@example.test', 'name' => 'Synthetic target', 'password' => Str::random(30), 'platform_role' => 'agent'])->refresh();
        $stranger = User::create(['email' => 'str-'.Str::random(6).'@example.test', 'name' => 'Synthetic stranger', 'password' => Str::random(30), 'platform_role' => 'agent'])->refresh();
        $campaign = DB::table('campaigns')->insertGetId(['organization_id' => $organization->id, 'code' => 'ZZ'.Str::random(4), 'name' => 'Shared', 'kind' => 'service', 'created_at' => now(), 'updated_at' => now()]);
        foreach ([$moderator, $agent, $stranger] as $person) {
            DB::table('organization_memberships')->insert(['organization_id' => $organization->id, 'user_id' => $person->id, 'role' => 'viewer']);
        }
        foreach ([$moderator, $agent] as $person) {
            DB::table('campaign_assignments')->insert(['organization_id' => $organization->id, 'user_id' => $person->id, 'campaign_id' => $campaign]);
        }
        $this->asMember($moderator);
        $this->postJson('/api/v1/identity/users/'.$stranger->id.'/suspend')->assertNotFound(); // shares no campaign
        $this->postJson('/api/v1/identity/users/'.$super->id.'/suspend')->assertNotFound(); // not even visible
        $this->postJson('/api/v1/identity/users/'.$moderator->id.'/suspend')->assertForbidden(); // not themselves
        $this->patchJson('/api/v1/identity/users/'.$agent->id, ['name' => 'Renamed'])->assertForbidden(); // no manage
        $this->postJson('/api/v1/identity/users/'.$agent->id.'/two-factor/reset')->assertForbidden(); // no reset permission
        $this->postJson('/api/v1/identity/users/'.$agent->id.'/revoke-sessions')->assertForbidden(); // no sessions permission
        $this->postJson('/api/v1/identity/users/'.$agent->id.'/suspend')->assertOk()->assertJsonPath('data.status', 'suspended');
        $this->postJson('/api/v1/identity/users/'.$agent->id.'/resume')->assertOk()->assertJsonPath('data.status', 'active');
        self::assertSame(2, DB::table('identity_audit_events')->where('actor_id', $moderator->id)->whereIn('action', ['identity.user.suspended', 'identity.user.resumed'])->count());
    }

    public function test_the_two_factor_reset_permission_works_the_same_way(): void
    {
        [, $organization] = $this->member('owner', 'admin');
        $role = $this->role(['identity.users.read', 'identity.users.reset_two_factor']);
        $helper = $this->holder($role, 'help');
        $agent = User::create(['email' => 'tfa-'.Str::random(6).'@example.test', 'name' => 'Synthetic agent', 'password' => Str::random(30), 'platform_role' => 'agent'])->refresh();
        $campaign = DB::table('campaigns')->insertGetId(['organization_id' => $organization->id, 'code' => 'ZY'.Str::random(4), 'name' => 'Shared', 'kind' => 'service', 'created_at' => now(), 'updated_at' => now()]);
        foreach ([$helper, $agent] as $person) {
            DB::table('organization_memberships')->insert(['organization_id' => $organization->id, 'user_id' => $person->id, 'role' => 'viewer']);
            DB::table('campaign_assignments')->insert(['organization_id' => $organization->id, 'user_id' => $person->id, 'campaign_id' => $campaign]);
        }
        DB::table('users')->where('id', $agent->id)->update(['two_factor_confirmed_at' => now(), 'two_factor_secret' => 'x']);
        $this->asMember($helper);
        $this->postJson('/api/v1/identity/users/'.$agent->id.'/suspend')->assertForbidden();
        $this->postJson('/api/v1/identity/users/'.$agent->id.'/two-factor/reset')->assertOk();
        self::assertNull(DB::table('users')->where('id', $agent->id)->value('two_factor_confirmed_at'));
    }
}
