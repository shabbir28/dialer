<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Modules\Identity\User;
use Illuminate\Support\Str;

final class PlatformAccessTest extends WorkspaceTestCase
{
    public function test_custom_roles_are_audited_assignable_and_confined_to_softphone(): void
    {
        [$super, $home] = $this->member();
        [$admin] = $this->member('owner', 'operator');
        [$foreignOwner, $foreign] = $this->member();
        $home->members()->attach($admin, ['role' => 'owner']);
        $roles = '/api/v1/identity/roles';
        $users = '/api/v1/identity/users';
        $base = '/api/v1/organizations/'.$home->id;
        $this->asMember($super);
        $createdRole = $this->postJson($roles, ['name' => 'Service Desk'])->assertCreated()
            ->assertJsonPath('data.name', 'Service Desk')->assertJsonPath('data.active_users', 0);
        $role = $createdRole->json('data.role');
        $this->assertDatabaseHas('identity_audit_events', [
            'actor_id' => $super->id, 'action' => 'identity.role.created', 'request_id' => $createdRole->headers->get('X-Request-ID'),
        ]);
        $this->postJson($roles, ['name' => 'service desk'])->assertUnprocessable();
        $this->postJson($roles, ['name' => 'Super_Admin'])->assertUnprocessable();
        $this->postJson($roles, ['name' => 'Unsafe', 'permissions' => ['identity.users.manage']])->assertUnprocessable();

        $this->asMember($admin);
        $this->getJson($roles)->assertOk()->assertJsonFragment(['role' => $role, 'name' => 'Service Desk']);
        $this->postJson($roles, ['name' => 'Other'])->assertForbidden();
        $values = ['name' => 'Synthetic desk', 'email' => Str::uuid().'@example.test', 'password' => Str::random(32)];
        $this->postJson($users, $values + ['role' => 'admin'])->assertForbidden();
        $this->postJson($users, $values + ['role' => 'super_admin'])->assertForbidden();
        $this->postJson($users, $values + ['role' => $role])->assertUnprocessable();
        $this->postJson($users, $values + ['role' => $role, 'organization_id' => $foreign->id])->assertNotFound();
        $this->postJson($users, $values + ['role' => 'custom:999999999999999999', 'organization_id' => $home->id])->assertUnprocessable();
        $this->patchJson($users.'/'.$super->id, ['role' => $role])->assertForbidden();
        $this->deleteJson($users.'/'.$super->id)->assertForbidden();
        $this->postJson($users.'/'.$super->id.'/revoke-sessions')->assertForbidden();
        $this->deleteJson($base.'/memberships/'.$super->id)->assertForbidden();

        $desk = $this->postJson($users, $values + ['role' => $role, 'organization_id' => $home->id])
            ->assertCreated()->assertJsonPath('data.role', $role)->assertJsonPath('data.role_name', 'Service Desk')->json('data.id');
        $this->assertDatabaseHas('organization_memberships', ['user_id' => $desk, 'organization_id' => $home->id, 'role' => 'viewer']);
        $this->asMember($foreignOwner);
        $other = $this->postJson($users, [...$values, 'email' => Str::uuid().'@example.test', 'role' => $role, 'organization_id' => $foreign->id])
            ->assertCreated()->json('data.id');
        $this->asMember($admin);
        $this->getJson($users)->assertOk()->assertJsonFragment(['id' => $desk])->assertJsonMissing(['id' => $other]);
        $this->getJson($roles)->assertOk()->assertJsonFragment(['role' => $role, 'name' => 'Service Desk', 'active_users' => 1]);
        $this->patchJson($users.'/'.$desk, ['name' => 'Changed'])->assertForbidden();

        $this->asMember(User::findOrFail($desk));
        $this->getJson('/api/v1/auth/me')->assertOk()->assertJsonPath('data.permissions', ['softphone.read']);
        $this->getJson('/api/v1/organizations')->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', $home->id);
        $this->getJson($base.'/softphone/extension')->assertOk()->assertJsonPath('data.mode', 'simulation');
        $call = [
            'client_ref' => (string) Str::uuid(), 'direction' => 'outbound', 'number' => '1001', 'outcome' => 'completed',
            'duration_seconds' => 3, 'started_at' => '2026-12-08T09:00:00Z', 'disposition' => null, 'notes' => null, 'transferred_to' => null,
        ];
        $this->postJson($base.'/softphone/calls', $call)->assertCreated()->assertJsonPath('data.mode', 'simulation');
        $this->getJson($base.'/softphone/calls')->assertOk()->assertJsonPath('meta.total', 1);
        $this->getJson('/api/v1/organizations/'.$foreign->id.'/softphone/calls')->assertNotFound();
        foreach ([$users, $roles, $base, $base.'/memberships', $base.'/agents', $base.'/campaigns', $base.'/overview', $base.'/configuration/disposition-codes'] as $path) {
            $this->getJson($path)->assertForbidden();
        }

        $this->asMember($super);
        $next = $this->postJson($roles, ['name' => 'Switchboard'])->assertCreated()->json('data.role');
        $this->patchJson($users.'/'.$desk, ['role' => $next])->assertOk()->assertJsonPath('data.role', $next);
        self::assertSame(2, User::findOrFail($desk)->session_version);
    }

    public function test_admin_can_manage_dispositions_within_the_workspace(): void
    {
        [$super, $workspace] = $this->member();
        [$admin, $other] = $this->member('owner', 'operator');
        $workspace->members()->attach($admin, ['role' => 'manager']);
        $base = '/api/v1/organizations/'.$workspace->id;
        $this->asMember($super);
        $this->postJson($base.'/configuration/agent-scripts', ['name' => 'Call script', 'fields' => ['wording' => 'Synthetic script']])
            ->assertCreated();

        $this->asMember($admin);
        $this->getJson($base.'/campaigns')->assertOk();
        $this->getJson($base.'/configuration-references/agent-scripts')->assertOk()->assertJsonPath('data.0.fields.wording', 'Synthetic script');
        foreach (['dial-patterns', 'audio-library', 'soundboards', 'time-conditions', 'agent-scripts', 'pause-codes', 'custom-fields', 'lead-filters', 'global-defaults'] as $kind) {
            $this->getJson($base.'/configuration/'.$kind)->assertForbidden();
            $this->postJson($base.'/configuration/'.$kind, [])->assertForbidden();
        }
        $this->getJson($base.'/settings')->assertForbidden();
        $this->postJson($base.'/settings', [])->assertForbidden();
        $this->getJson('/api/v1/system/settings')->assertForbidden();
        $this->getJson($base.'/softphone/extension')->assertForbidden();
        $this->getJson($base.'/audio-library/1/clip')->assertForbidden();
        $this->postJson($base.'/lead-filters/preview', [])->assertForbidden();
        $request = ['name' => 'Reached', 'fields' => ['code' => 'REACH', 'category' => 'Contact', 'position' => 1]];
        $dispositions = $base.'/configuration/disposition-codes';
        $this->postJson($dispositions, $request)->assertCreated();
        $this->getJson($dispositions)->assertOk()->assertJsonPath('data.0.name', 'Reached');
        $this->asMember($super);
        $this->getJson('/api/v1/organizations/'.$other->id.'/configuration/disposition-codes')->assertNotFound();
    }
}
