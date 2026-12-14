<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Modules\Identity\User;
use Illuminate\Support\Str;

final class UserVicidialTest extends WorkspaceTestCase
{
    public function test_user_screen_settings_are_saved_and_the_user_level_sets_the_role_as_in_vicidial(): void
    {
        [$super, $org] = $this->member();
        $this->asMember($super);
        $id = $this->postJson('/api/v1/identity/users', ['name' => 'Ali', 'email' => 'ali.'.Str::lower(Str::random(6)).'@goconnectivo.com',
            'password' => 'Agent-12345678', 'role' => 'agent', 'organization_id' => $org->id])->assertCreated()->json('data.id');
        $campaign = $this->postJson('/api/v1/organizations/'.$org->id.'/campaigns', ['code' => 'RANK', 'name' => 'Ranked', 'kind' => 'outreach'])->assertCreated()->json('data.id');
        $url = '/api/v1/identity/users/'.$id.'/settings';

        $this->getJson($url)->assertOk()->assertJsonPath('data.user_level', 1)->assertJsonPath('data.vicidial.hotkeys_active', '0');
        $this->putJson($url, ['user_level' => 3, 'vicidial' => ['hotkeys_active' => '1', 'user_code' => 'A-17', 'custom_one' => 'Night shift'],
            'campaign_ranks' => [(string) $campaign => 5]])->assertOk()
            ->assertJsonPath('data.user_level', 3)->assertJsonPath('data.vicidial.hotkeys_active', '1')->assertJsonPath('data.campaign_ranks.'.$campaign, 5);
        $this->assertSame('agent', User::find($id)->platform_role);
        $row = collect($this->getJson('/api/v1/identity/users?per_page=100')->json('data'))->firstWhere('id', $id);
        $this->assertSame([3, 'agent'], [$row['user_level'], $row['role']]);

        // Level 7 makes a Team Lead and level 8 an Admin; the other settings stay.
        $this->putJson($url, ['user_level' => 7])->assertOk()->assertJsonPath('data.user_level', 7)->assertJsonPath('data.vicidial.custom_one', 'Night shift');
        $this->assertSame('team_lead', User::find($id)->platform_role);
        $this->putJson($url, ['user_level' => 8])->assertOk();
        $this->assertSame('operator', User::find($id)->platform_role);
        $this->putJson($url, ['user_level' => 1])->assertOk();
        $this->assertSame('agent', User::find($id)->platform_role);

        foreach ([['user_level' => 10], ['vicidial' => ['not_a_setting' => 'x']], ['vicidial' => ['hotkeys_active' => '7']], ['campaign_ranks' => [(string) $campaign => 10]], ['role' => 'admin']] as $bad) {
            $this->putJson($url, $bad)->assertStatus(422);
        }
        $this->putJson('/api/v1/identity/users/'.$super->id.'/settings', ['user_level' => 1])->assertForbidden();

        // A Team Lead keeps their agent's options but cannot change the agent's level into a manager's.
        $lead = User::find($this->postJson('/api/v1/identity/users', ['name' => 'Lead', 'email' => 'lead.'.Str::lower(Str::random(6)).'@goconnectivo.com',
            'password' => 'Lead-12345678', 'role' => 'team_lead', 'organization_id' => $org->id])->assertCreated()->json('data.id'));
        foreach ([$lead->id, $id] as $member) {
            $this->putJson('/api/v1/organizations/'.$org->id.'/campaign-assignments/'.$member, ['campaign_ids' => [$campaign]])->assertOk();
        }
        $this->asMember($lead);
        $this->putJson($url, ['vicidial' => ['user_nickname' => 'Ace']])->assertOk()->assertJsonPath('data.vicidial.user_nickname', 'Ace');
        $this->putJson($url, ['user_level' => 8])->assertForbidden();
        $this->assertSame('agent', User::find($id)->platform_role);
    }
}
