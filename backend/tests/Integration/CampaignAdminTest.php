<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Modules\Identity\PlatformRole;
use App\Modules\Identity\TeamRoles;
use App\Modules\Identity\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class CampaignAdminTest extends WorkspaceTestCase
{
    private function campaignAdmin(int $org, int $campaign): User
    {
        $role = PlatformRole::query()->firstOrNew(['name_key' => 'campaign admin']);
        $role->name = 'Campaign Admin';
        $role->permissions = TeamRoles::PERMISSIONS['Campaign Admin'];
        $role->save();
        $admin = User::create(['email' => Str::uuid().'@example.test', 'name' => 'Campaign Admin', 'password' => Str::random(36),
            'platform_role' => 'custom', 'platform_role_id' => $role->id])->forceFill(['user_level' => 5]);
        $admin->save();
        DB::table('organization_memberships')->insert(['organization_id' => $org, 'user_id' => $admin->id, 'role' => 'viewer']);
        DB::table('campaign_assignments')->insert(['organization_id' => $org, 'user_id' => $admin->id, 'campaign_id' => $campaign, 'created_at' => now()]);

        return $admin->refresh();
    }

    public function test_a_campaign_admin_creates_and_sees_only_team_leads_and_agents_of_their_own_campaign(): void
    {
        [$super, $org] = $this->member();
        $this->asMember($super);
        $mine = $this->postJson('/api/v1/organizations/'.$org->id.'/campaigns', ['code' => 'FE', 'name' => 'FE', 'kind' => 'outreach'])->assertCreated()->json('data.id');
        $other = $this->postJson('/api/v1/organizations/'.$org->id.'/campaigns', ['code' => 'MED', 'name' => 'Medicare', 'kind' => 'outreach'])->assertCreated()->json('data.id');
        $stranger = (int) $this->postJson('/api/v1/identity/users', ['name' => 'Stranger', 'email' => 'stranger.'.Str::random(5).'@goconnectivo.com',
            'password' => 'Agent-12345678', 'role' => 'agent', 'organization_id' => $org->id])->assertCreated()->json('data.id');
        $this->putJson('/api/v1/organizations/'.$org->id.'/campaign-assignments/'.$stranger, ['campaign_ids' => [$other]])->assertOk();
        $admin = $this->campaignAdmin($org->id, $mine);

        $this->asMember($admin);
        $this->assertContains('identity.users.manage_campaign', $this->getJson('/api/v1/auth/me')->assertOk()->json('data.permissions'));

        $lead = (int) $this->postJson('/api/v1/identity/users', ['name' => 'Lead', 'email' => 'lead.'.Str::random(5).'@goconnectivo.com',
            'password' => 'Lead-12345678', 'role' => 'team_lead', 'organization_id' => $org->id])->assertCreated()->json('data.id');
        $agent = (int) $this->postJson('/api/v1/identity/users', ['name' => 'Agent', 'email' => 'agent.'.Str::random(5).'@goconnectivo.com',
            'password' => 'Agent-12345678', 'role' => 'agent', 'organization_id' => $org->id])->assertCreated()->json('data.id');
        foreach ([$lead, $agent] as $user) {
            $this->putJson('/api/v1/organizations/'.$org->id.'/campaign-assignments/'.$user, ['campaign_ids' => [$mine]])->assertOk();
        }
        // Another campaign is out of reach, and so is every other kind of account.
        $this->putJson('/api/v1/organizations/'.$org->id.'/campaign-assignments/'.$agent, ['campaign_ids' => [$other]])->assertStatus(422);
        $this->postJson('/api/v1/identity/users', ['name' => 'Admin', 'email' => 'adm.'.Str::random(5).'@goconnectivo.com',
            'password' => 'Admin-12345678', 'role' => 'admin'])->assertForbidden();

        $ids = collect($this->getJson('/api/v1/identity/users')->assertOk()->json('data'))->pluck('id')->all();
        $this->assertContains($lead, $ids);
        $this->assertContains($agent, $ids);
        $this->assertNotContains($stranger, $ids);
        $this->assertNotContains($super->id, $ids);

        $this->patchJson('/api/v1/identity/users/'.$agent, ['name' => 'Agent renamed'])->assertOk();
        $this->patchJson('/api/v1/identity/users/'.$stranger, ['name' => 'Nope'])->assertNotFound();
        $this->deleteJson('/api/v1/identity/users/'.$stranger)->assertNotFound();
        $this->deleteJson('/api/v1/identity/users/'.$agent)->assertOk();
    }
}
