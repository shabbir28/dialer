<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Modules\Identity\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class UserDeleteTest extends WorkspaceTestCase
{
    public function test_a_deleted_user_leaves_the_directory_loses_access_and_frees_the_address(): void
    {
        [$super, $org] = $this->member();
        $this->asMember($super);
        $email = 'delete.me.'.Str::lower(Str::random(6)).'@goconnectivo.com';
        $id = $this->postJson('/api/v1/identity/users', ['name' => 'Delete Me', 'email' => $email, 'password' => 'Delete-123456',
            'role' => 'agent', 'organization_id' => $org->id])->assertCreated()->json('data.id');
        $campaign = $this->postJson('/api/v1/organizations/'.$org->id.'/campaigns', ['code' => 'DEL', 'name' => 'Del', 'kind' => 'outreach'])->assertCreated()->json('data.id');
        $this->putJson('/api/v1/organizations/'.$org->id.'/campaign-assignments/'.$id, ['campaign_ids' => [$campaign]])->assertOk();
        DB::table('sessions')->insert(['id' => Str::random(40), 'user_id' => $id, 'payload' => '', 'last_activity' => time()]);

        $this->deleteJson('/api/v1/identity/users/'.$id.'/account')->assertOk()->assertJsonPath('data.deleted', true)->assertJsonPath('data.id', $id);

        $row = User::find($id);
        $this->assertNotNull($row, 'the row stays for history');
        $this->assertFalse($row->active);
        $this->assertNotNull($row->deleted_at);
        $this->assertNotSame($email, $row->email);
        $this->assertSame(0, DB::table('organization_memberships')->where('user_id', $id)->count());
        $this->assertSame(0, DB::table('campaign_assignments')->where('user_id', $id)->count());
        $this->assertSame(0, DB::table('sessions')->where('user_id', $id)->count());
        $this->assertNotContains($id, array_column($this->getJson('/api/v1/identity/users?per_page=100')->assertOk()->json('data'), 'id'));
        $this->assertSame(1, DB::table('identity_audit_events')->where('action', 'identity.user.deleted')->where('resource_id', (string) $id)->count());

        // The address can be used again, and the deleted account cannot be deleted twice.
        $this->postJson('/api/v1/identity/users', ['name' => 'Again', 'email' => $email, 'password' => 'Again-123456', 'role' => 'agent',
            'organization_id' => $org->id])->assertCreated();
        $this->deleteJson('/api/v1/identity/users/'.$id.'/account')->assertForbidden();
    }

    public function test_a_deactivated_user_can_be_deleted(): void
    {
        [$super, $org] = $this->member();
        $this->asMember($super);
        $id = $this->postJson('/api/v1/identity/users', ['name' => 'Gone', 'email' => 'gone.'.Str::lower(Str::random(6)).'@goconnectivo.com',
            'password' => 'Gone-1234567', 'role' => 'agent', 'organization_id' => $org->id])->assertCreated()->json('data.id');
        $this->deleteJson('/api/v1/identity/users/'.$id)->assertOk();
        $this->assertFalse(User::find($id)->active);

        $this->deleteJson('/api/v1/identity/users/'.$id.'/account')->assertOk()->assertJsonPath('data.deleted', true);
        $this->assertNotNull(User::find($id)->deleted_at);
    }

    public function test_nobody_deletes_themselves_or_a_super_admin_and_an_agent_cannot_delete(): void
    {
        [$super, $org] = $this->member();
        $other = User::create(['name' => 'Other super', 'email' => Str::uuid().'@goconnectivo.com', 'password' => Str::random(20), 'platform_role' => 'admin']);
        $this->asMember($super);
        $this->deleteJson('/api/v1/identity/users/'.$super->id.'/account')->assertForbidden();
        $this->deleteJson('/api/v1/identity/users/'.$other->id.'/account')->assertForbidden();
        $this->deleteJson('/api/v1/identity/users/999999999/account')->assertNotFound();
        $this->assertTrue(User::find($other->id)->active);

        [$agent] = $this->member('viewer', 'agent');
        $this->asMember($agent);
        $this->deleteJson('/api/v1/identity/users/'.$other->id.'/account')->assertForbidden();
        $this->assertNull(User::find($other->id)->deleted_at);
    }
}
