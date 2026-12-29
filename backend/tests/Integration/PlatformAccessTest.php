<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Modules\Identity\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class PlatformAccessTest extends WorkspaceTestCase
{
    public function test_role_actions_enforce_manager_access_and_preserve_assignments(): void
    {
        [$super] = $this->member();
        [$admin] = $this->member('owner', 'operator');
        $roles = '/api/v1/identity/roles';
        $this->asMember($super);
        $code = $this->postJson($roles, ['name' => 'Desk staff'])->assertCreated()
            ->assertJsonPath('data.can_delete', true)->json('data.role');
        $id = (int) substr($code, 7);
        $path = $roles.'/'.$id;
        $rename = ['name' => 'Front desk', 'expected_name' => 'Desk staff'];
        $this->postJson($roles, ['name' => 'Back office'])->assertCreated();
        $this->asMember($admin);
        $this->getJson($roles)->assertOk()->assertJsonFragment(['can_delete' => false]);
        $this->patchJson($path, $rename)->assertForbidden();
        $this->deleteJson($path, ['expected_name' => 'Desk staff'])->assertForbidden();

        $this->asMember($super);
        $this->patchJson($path, ['name' => 'Agent', 'expected_name' => 'Desk staff'])->assertUnprocessable();
        $this->patchJson($path, ['name' => 'back office', 'expected_name' => 'Desk staff'])->assertUnprocessable();
        $this->patchJson($path, $rename + ['colour' => 'red'])->assertUnprocessable(); // unknown field
        $this->deleteJson($path)->assertUnprocessable();
        [$assignee] = $this->member();
        $assignee->update(['platform_role' => 'custom', 'platform_role_id' => $id]);
        $saved = $this->patchJson($path, $rename)->assertOk()->assertJsonPath('data.name', 'Front desk')
            ->assertJsonPath('data.role', $code)->assertJsonPath('data.active_users', 1)->assertJsonPath('data.can_delete', false);
        $this->assertDatabaseHas('identity_audit_events', ['action' => 'identity.role.updated', 'actor_id' => $super->id,
            'resource_id' => (string) $id, 'request_id' => $saved->headers->get('X-Request-ID')]);
        self::assertSame($id, $assignee->fresh()->platform_role_id);
        $this->patchJson($path, $rename)->assertConflict();
        $this->deleteJson($path, ['expected_name' => 'Front desk'])->assertConflict();
        $assignee->forceFill(['active' => false])->save();
        $this->getJson($roles)->assertOk()->assertJsonFragment(['role' => $code, 'name' => 'Front desk', 'active_users' => 0, 'can_delete' => false]);
        $this->deleteJson($path, ['expected_name' => 'Front desk'])->assertConflict();
        $assignee->update(['platform_role' => 'operator', 'platform_role_id' => null]);
        $this->deleteJson($path, ['expected_name' => 'Desk staff'])->assertConflict();
        $deleted = $this->deleteJson($path, ['expected_name' => 'Front desk'])->assertOk()->assertJsonPath('data.deleted', true);
        $this->assertDatabaseHas('identity_audit_events', ['action' => 'identity.role.deleted',
            'resource_id' => (string) $id, 'request_id' => $deleted->headers->get('X-Request-ID')]);
        $this->getJson($roles)->assertOk()->assertJsonMissing(['role' => $code]);
        $this->deleteJson($path, ['expected_name' => 'Front desk'])->assertNotFound();
    }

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
        $values = ['name' => 'Synthetic desk', 'email' => Str::uuid().'@goconnectivo.com', 'password' => Str::random(32)];
        $this->postJson($users, $values + ['role' => 'admin'])->assertForbidden();
        $this->postJson($users, $values + ['role' => 'super_admin'])->assertForbidden();
        $this->postJson($users, $values + ['role' => $role])->assertUnprocessable();
        $this->postJson($users, $values + ['role' => $role, 'organization_id' => $foreign->id])->assertNotFound();
        $this->postJson($users, $values + ['role' => 'custom:999999999999999999', 'organization_id' => $home->id])->assertUnprocessable();
        $this->patchJson($users.'/'.$super->id, ['role' => $role])->assertNotFound();   // a Super Admin is not even listed for these roles
        $this->deleteJson($users.'/'.$super->id)->assertNotFound();
        $this->postJson($users.'/'.$super->id.'/revoke-sessions')->assertNotFound();
        $this->deleteJson($base.'/memberships/'.$super->id)->assertForbidden();

        $desk = $this->postJson($users, $values + ['role' => $role, 'organization_id' => $home->id])
            ->assertCreated()->assertJsonPath('data.role', $role)->assertJsonPath('data.role_name', 'Service Desk')->json('data.id');
        $this->assertDatabaseHas('organization_memberships', ['user_id' => $desk, 'organization_id' => $home->id, 'role' => 'viewer']);
        $this->asMember($foreignOwner);
        $other = $this->postJson($users, [...$values, 'email' => Str::uuid().'@goconnectivo.com', 'role' => $role, 'organization_id' => $foreign->id])
            ->assertCreated()->json('data.id');
        $this->asMember($admin);
        // An Admin sees and edits every user but a Super Admin, with or without a shared campaign.
        $this->getJson($users)->assertOk()->assertJsonFragment(['id' => $desk]);
        $campaign = DB::table('campaigns')->insertGetId(['organization_id' => $home->id, 'code' => 'DESK', 'name' => 'Desk', 'kind' => 'service', 'provider_key' => 'desk', 'current_version' => 0]);
        foreach ([$admin->id, $desk] as $member) {
            DB::table('campaign_assignments')->insert(['organization_id' => $home->id, 'user_id' => $member, 'campaign_id' => $campaign, 'created_at' => now()]);
        }
        $this->getJson($users)->assertOk()->assertJsonFragment(['id' => $desk])->assertJsonMissing(['id' => $other]);
        $this->getJson($roles)->assertOk()->assertJsonFragment(['role' => $role, 'name' => 'Service Desk', 'active_users' => 1]);
        $this->patchJson($users.'/'.$desk, ['name' => 'Changed'])->assertOk();   // an Admin edits everybody in their workspaces but Super Admins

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
        foreach (['audio-library', 'soundboards', 'time-conditions', 'agent-scripts', 'pause-codes', 'custom-fields', 'lead-filters', 'global-defaults'] as $kind) {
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

    public function test_user_creation_assigns_only_an_available_extension_in_the_selected_workspace(): void
    {
        [$super, $workspace] = $this->member();
        [$otherOwner, $otherWorkspace] = $this->member();
        $base = '/api/v1/organizations/'.$workspace->id;
        $otherBase = '/api/v1/organizations/'.$otherWorkspace->id;
        $users = '/api/v1/identity/users';
        $this->asMember($otherOwner);
        $this->postJson($otherBase.'/carrier-assets', [
            'name' => 'Other desk', 'code' => 'OTHER_DESK', 'kind' => 'endpoint',
            'profile' => ['number' => '108', 'status' => 'Active'],
        ])->assertCreated();
        $foreignProfile = $this->getJson($otherBase.'/configuration/extension-profiles')->assertOk()->json('data.0.id');

        $this->asMember($super);
        $this->postJson($base.'/carrier-assets', [
            'name' => 'Training desk', 'code' => 'TRAINING_DESK', 'kind' => 'endpoint',
            'profile' => ['number' => '109', 'status' => 'Active', 'softphone' => 'Yes'],
        ])->assertCreated();
        $profile = $this->getJson($base.'/configuration/extension-profiles')->assertOk()->json('data.0.id');
        $role = $this->postJson('/api/v1/identity/roles', ['name' => 'Training desk access'])->assertCreated()->json('data.role');
        $values = ['name' => 'Synthetic trainee', 'email' => Str::uuid().'@goconnectivo.com', 'password' => Str::random(32), 'role' => $role];

        $this->postJson($users, $values + ['organization_id' => $workspace->id, 'extension_id' => $foreignProfile])
            ->assertUnprocessable()->assertJsonValidationErrors('extension_id', 'error.details');
        $this->assertDatabaseMissing('users', ['email' => $values['email']]);

        $user = $this->postJson($users, $values + ['organization_id' => $workspace->id, 'extension_id' => $profile])
            ->assertCreated()->json('data.id');
        $this->assertDatabaseHas('organization_memberships', ['organization_id' => $workspace->id, 'user_id' => $user, 'role' => 'viewer']);
        $this->getJson($base.'/configuration/extension-profiles')->assertOk()
            ->assertJsonPath('data.0.fields.assigned_user_id', $user)->assertJsonPath('data.0.version', 2);
        $this->assertDatabaseHas('identity_audit_events', [
            'resource_id' => $profile, 'action' => 'configuration.extension-profiles.updated', 'actor_id' => $super->id,
        ]);

        $duplicate = array_replace($values, ['email' => Str::uuid().'@goconnectivo.com']);
        $this->postJson($users, $duplicate + ['organization_id' => $workspace->id, 'extension_id' => $profile])->assertUnprocessable();
        $this->assertDatabaseMissing('users', ['email' => $duplicate['email']]);
    }

    public function test_a_super_admin_owns_the_workspaces_of_whoever_made_them_so_the_dashboard_opens(): void
    {
        [$super, $mine] = $this->member();
        [, $other] = $this->member();
        $owned = fn (int $user): array => DB::table('organization_memberships')->where('user_id', $user)->where('role', 'owner')
            ->whereIn('organization_id', [$mine->id, $other->id])->orderBy('organization_id')->pluck('organization_id')->map(fn ($o): int => (int) $o)->all();
        $this->asMember($super);

        // A new Super Admin account.
        $id = $this->postJson('/api/v1/identity/users', ['name' => 'New super', 'email' => 'super.'.Str::lower(Str::random(6)).'@goconnectivo.com',
            'password' => 'Admin-12345678', 'role' => 'super_admin'])->assertCreated()->json('data.id');
        $this->assertSame([$mine->id], $owned($id), 'Only the creator\'s workspaces, never another tenant\'s.');
        $this->asMember(User::findOrFail($id));
        $this->getJson('/api/v1/organizations/'.$mine->id.'/dashboard/kpis')->assertOk();

        // An agent made a Super Admin: their workspace membership becomes an owner's.
        $this->asMember($super);
        $agent = $this->postJson('/api/v1/identity/users', ['name' => 'Promoted', 'email' => 'agent.'.Str::lower(Str::random(6)).'@goconnectivo.com',
            'password' => 'Agent-12345678', 'role' => 'agent', 'organization_id' => $mine->id])->assertCreated()->json('data.id');
        $this->patchJson('/api/v1/identity/users/'.$agent, ['role' => 'super_admin'])->assertOk();
        $this->assertSame([$mine->id], $owned($agent));
        $this->assertSame(1, DB::table('organization_memberships')->where('user_id', $agent)->count());

        // An Admin still joins a workspace only when a manager adds them.
        $admin = $this->postJson('/api/v1/identity/users', ['name' => 'New admin', 'email' => 'admin.'.Str::lower(Str::random(6)).'@goconnectivo.com',
            'password' => 'Admin-12345678', 'role' => 'admin'])->assertCreated()->json('data.id');
        $this->assertDatabaseMissing('organization_memberships', ['user_id' => $admin]);
    }
}
