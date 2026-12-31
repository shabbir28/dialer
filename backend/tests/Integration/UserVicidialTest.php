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
        $this->putJson($url, ['user_level' => 1, 'vicidial' => ['hotkeys_active' => '1', 'user_code' => 'A-17', 'custom_one' => 'Night shift'],
            'campaign_ranks' => [(string) $campaign => 5]])->assertOk()
            ->assertJsonPath('data.user_level', 1)->assertJsonPath('data.vicidial.hotkeys_active', '1')->assertJsonPath('data.campaign_ranks.'.$campaign, 5);
        $this->assertSame('agent', User::find($id)->platform_role);
        $row = collect($this->getJson('/api/v1/identity/users?per_page=100')->json('data'))->firstWhere('id', $id);
        $this->assertSame([1, 'agent'], [$row['user_level'], $row['role']]);

        // Level 2 makes a Team Lead, 4 to 6 the QA, Campaign Admin and Operations Admin roles and 7 an Admin; the other settings stay.
        $this->putJson($url, ['user_level' => 2])->assertOk()->assertJsonPath('data.user_level', 2)->assertJsonPath('data.vicidial.custom_one', 'Night shift');
        $this->assertSame('team_lead', User::find($id)->platform_role);
        foreach ([4 => 'qa', 5 => 'campaign admin', 6 => 'operations admin'] as $level => $name) {
            $this->putJson($url, ['user_level' => $level])->assertOk()->assertJsonPath('data.user_level', $level);
            $person = User::find($id);
            $this->assertSame(['custom', $name], [$person->platform_role, \App\Modules\Identity\PlatformRole::find($person->platform_role_id)->name_key]);
        }
        // A level whose role was never created is refused with a hint, not saved half-way.
        \Illuminate\Support\Facades\DB::table('users')->where('id', $id)->update(['platform_role' => 'agent', 'platform_role_id' => null]);
        \Illuminate\Support\Facades\DB::table('identity_platform_roles')->where('name_key', 'qa')->delete();
        $this->putJson($url, ['user_level' => 4])->assertStatus(422);
        $this->putJson($url, ['user_level' => 7])->assertOk();
        $this->assertSame('operator', User::find($id)->platform_role);
        $this->putJson($url, ['user_level' => 1])->assertOk();
        $this->assertSame('agent', User::find($id)->platform_role);

        foreach ([['user_level' => 10], ['user_level' => 9], ['vicidial' => ['not_a_setting' => 'x']], ['vicidial' => ['hotkeys_active' => '7']], ['campaign_ranks' => [(string) $campaign => 10]], ['campaign_grades' => [(string) $campaign => 0]], ['campaign_grades' => [(string) $campaign => 11]], ['campaign_grades' => ['x' => 5]], ['role' => 'admin']] as $bad) {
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
        $this->putJson($url, ['user_level' => 7])->assertForbidden();
        $this->assertSame('agent', User::find($id)->platform_role);
    }
}
