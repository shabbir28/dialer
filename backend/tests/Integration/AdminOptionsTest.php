<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Modules\Identity\User;
use Illuminate\Support\Str;

final class AdminOptionsTest extends WorkspaceTestCase
{
    public function test_admin_interface_options_take_access_away_from_an_admin_only(): void
    {
        [$super, $org] = $this->member();
        $this->asMember($super);
        $adminId = $this->postJson('/api/v1/identity/users', ['name' => 'Boss', 'email' => 'boss.'.Str::lower(Str::random(6)).'@goconnectivo.com',
            'password' => 'Admin-12345678', 'role' => 'admin'])->assertCreated()->json('data.id');
        $this->postJson('/api/v1/organizations/'.$org->id.'/memberships', ['user_id' => $adminId, 'role' => 'manager'])->assertCreated();
        $campaign = $this->postJson('/api/v1/organizations/'.$org->id.'/campaigns', ['code' => 'OPT', 'name' => 'Options', 'kind' => 'outreach'])->assertCreated()->json('data.id');
        $this->putJson('/api/v1/organizations/'.$org->id.'/campaign-assignments/'.$adminId, ['campaign_ids' => [$campaign]])->assertOk();
        $admin = fn (): User => User::find($adminId);

        // Saving the page with its defaults keeps everything the Admin role allows.
        $before = $admin()->permissions();
        $this->putJson('/api/v1/identity/users/'.$adminId.'/settings', ['vicidial' => ['user_nickname' => 'Boss']])->assertOk();
        $this->assertEqualsCanonicalizing($before, $admin()->permissions());

        $this->putJson('/api/v1/identity/users/'.$adminId.'/settings', ['vicidial' => ['view_reports' => '0', 'modify_campaigns' => '0', 'delete_campaigns' => '0',
            'modify_lists' => '0', 'delete_lists' => '0', 'load_leads' => '0', 'modify_leads' => '1', 'modify_users' => '0']])->assertOk();
        $permissions = $admin()->permissions();
        foreach (['reports.read', 'reports.manage', 'monitoring.read', 'campaigns.manage', 'identity.users.create_custom'] as $gone) {
            $this->assertNotContains($gone, $permissions);
        }
        foreach (['leads.manage', 'campaigns.read', 'carriers.manage', 'identity.users.read'] as $kept) {
            $this->assertContains($kept, $permissions, 'one list option still on keeps '.$kept);
        }

        // The server refuses what was taken away.
        $this->asMember($admin());
        $this->patchJson('/api/v1/organizations/'.$org->id.'/campaigns/'.$campaign, ['name' => 'Renamed'])->assertForbidden();
        $this->getJson('/api/v1/organizations/'.$org->id.'/monitoring/realtime')->assertForbidden();
        $this->postJson('/api/v1/identity/users', ['name' => 'X', 'email' => 'x.'.Str::lower(Str::random(6)).'@goconnectivo.com', 'password' => 'Agent-12345678',
            'role' => 'agent', 'organization_id' => $org->id])->assertForbidden();
        // and an Admin cannot give access back to themselves.
        $this->assertContains($this->putJson('/api/v1/identity/users/'.$adminId.'/settings', ['vicidial' => ['view_reports' => '1']])->status(), [403, 404]);
        $this->assertNotContains('reports.read', $admin()->permissions());

        // A Super Admin is never limited by these options, and cannot change their own.
        $this->asMember($super);
        $this->putJson('/api/v1/identity/users/'.$super->id.'/settings', ['vicidial' => ['view_reports' => '0']])->assertForbidden();
        $this->assertContains('reports.read', User::find($super->id)->permissions());
        $this->putJson('/api/v1/identity/users/'.$adminId.'/settings', ['vicidial' => ['view_reports' => '1', 'modify_campaigns' => '1']])->assertOk();
        $this->assertContains('campaigns.manage', $admin()->permissions());
    }
}
