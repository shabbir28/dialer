<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Modules\Identity\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class TeamLeadTest extends WorkspaceTestCase
{
    private function create(string $role, int $org, string $name): int
    {
        return (int) $this->postJson('/api/v1/identity/users', ['name' => $name, 'email' => Str::lower($name).'.'.Str::lower(Str::random(6)).'@goconnectivo.com',
            'password' => 'Lead-12345678', 'role' => $role, 'organization_id' => $org])->assertCreated()->json('data.id');
    }

    private function softphoneCall(int $org, int $user, string $number): void
    {
        DB::table('softphone_calls')->insert(['organization_id' => $org, 'user_id' => $user, 'client_ref' => (string) Str::uuid(), 'direction' => 'out',
            'number' => $number, 'outcome' => 'answered', 'duration_seconds' => 30, 'started_at' => now(), 'created_at' => now()]);
    }

    public function test_a_team_lead_reads_dashboard_monitoring_users_and_call_history_of_their_own_campaigns_only(): void
    {
        [$super, $org] = $this->member();
        $this->asMember($super);
        $this->postJson('/api/v1/identity/users', ['name' => 'No workspace', 'email' => 'nows.'.Str::random(5).'@goconnectivo.com',
            'password' => 'Lead-12345678', 'role' => 'team_lead'])->assertStatus(422)->assertJsonValidationErrors('organization_id', 'error.details');
        $lead = $this->create('team_lead', $org->id, 'Lead');
        $mine = $this->create('agent', $org->id, 'Mine');
        $other = $this->create('agent', $org->id, 'Other');
        $fe = $this->postJson('/api/v1/organizations/'.$org->id.'/campaigns', ['code' => 'FE', 'name' => 'FE', 'kind' => 'outreach'])->assertCreated()->json('data.id');
        $med = $this->postJson('/api/v1/organizations/'.$org->id.'/campaigns', ['code' => 'MED', 'name' => 'Medicare', 'kind' => 'outreach'])->assertCreated()->json('data.id');
        foreach ([[$lead, $fe], [$mine, $fe], [$other, $med]] as [$user, $campaign]) {
            $this->putJson('/api/v1/organizations/'.$org->id.'/campaign-assignments/'.$user, ['campaign_ids' => [$campaign]])->assertOk();
        }
        $this->softphoneCall($org->id, $mine, '15550001111');
        $this->softphoneCall($org->id, $other, '15550002222');

        $this->asMember(User::find($lead));
        $me = $this->getJson('/api/v1/auth/me')->assertOk()->json('data');
        $this->assertSame('team_lead', $me['role']);
        foreach (['identity.users.read', 'monitoring.read', 'calls.read', 'campaigns.read'] as $permission) {
            $this->assertContains($permission, $me['permissions']);
        }
        foreach (['identity.users.manage', 'identity.users.create_custom', 'campaigns.manage', 'settings.read'] as $permission) {
            $this->assertNotContains($permission, $me['permissions']);
        }

        // Users: only agents who share a campaign. Those can be renamed, signed out, deactivated and deleted;
        // nobody else can, roles never change and no account is created.
        $ids = array_column($this->getJson('/api/v1/identity/users?per_page=100')->assertOk()->json('data'), 'id');
        $this->assertContains($mine, $ids);
        $this->assertNotContains($other, $ids);
        $this->postJson('/api/v1/identity/users', ['name' => 'X', 'email' => 'x.'.Str::random(5).'@goconnectivo.com', 'password' => 'Lead-12345678',
            'role' => 'agent', 'organization_id' => $org->id])->assertForbidden();
        $this->patchJson('/api/v1/identity/users/'.$mine, ['name' => 'Mine Renamed'])->assertOk()->assertJsonPath('data.name', 'Mine Renamed');
        $this->patchJson('/api/v1/identity/users/'.$mine, ['name' => 'Mine Renamed', 'role' => 'agent'])->assertOk();
        $this->patchJson('/api/v1/identity/users/'.$mine, ['role' => 'admin'])->assertForbidden();
        $this->patchJson('/api/v1/identity/users/'.$other, ['name' => 'Not mine'])->assertForbidden();
        $this->patchJson('/api/v1/identity/users/'.$super->id, ['name' => 'Boss'])->assertForbidden();
        $this->patchJson('/api/v1/identity/users/'.$lead, ['name' => 'Myself'])->assertForbidden();
        $this->postJson('/api/v1/identity/users/'.$mine.'/revoke-sessions', [])->assertOk();
        $this->deleteJson('/api/v1/identity/users/'.$other)->assertForbidden();
        $this->deleteJson('/api/v1/identity/users/'.$other.'/account')->assertForbidden();
        $this->deleteJson('/api/v1/identity/users/'.$super->id.'/account')->assertForbidden();
        $this->assertSame('agent', User::find($mine)->platform_role);
        $this->assertTrue(User::find($other)->active);

        // Dashboard and live monitoring open; the campaign list is limited and the dial level cannot be changed.
        $this->getJson('/api/v1/organizations/'.$org->id.'/overview')->assertOk();
        $campaigns = array_column($this->getJson('/api/v1/organizations/'.$org->id.'/monitoring/realtime')->assertOk()->json('data.campaigns'), 'id');
        $this->assertSame([$fe], $campaigns);
        $this->patchJson('/api/v1/organizations/'.$org->id.'/campaigns/'.$fe, ['options' => ['dial_level' => 2], 'expected_revision' => 1])->assertForbidden();

        // Call history: the calls of agents in the Team Lead's campaigns only.
        $numbers = array_column($this->getJson('/api/v1/organizations/'.$org->id.'/call-history')->assertOk()->json('data'), 'number');
        $this->assertSame(['15550001111'], $numbers);
        $otherCall = (int) DB::table('softphone_calls')->where('user_id', $other)->value('id');
        $this->getJson('/api/v1/organizations/'.$org->id.'/call-history/'.$otherCall)->assertNotFound();

        // Not part of the Team Lead portal.
        $this->getJson('/api/v1/organizations/'.$org->id.'/chat/conversations')->assertForbidden();

        // Finally the Team Lead deactivates and deletes their own agent.
        $this->deleteJson('/api/v1/identity/users/'.$mine)->assertOk();
        $this->assertFalse(User::find($mine)->active);
        $this->deleteJson('/api/v1/identity/users/'.$mine.'/account')->assertOk()->assertJsonPath('data.deleted', true);
        $this->assertNotNull(User::find($mine)->deleted_at);
    }
}
