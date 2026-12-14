<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Modules\Identity\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class AdminDataOptionsTest extends WorkspaceTestCase
{
    public function test_data_hiding_admin_options_mask_what_the_admin_sees_and_never_a_super_admin(): void
    {
        [$super, $org] = $this->member();
        $this->asMember($super);
        $adminId = $this->postJson('/api/v1/identity/users', ['name' => 'Boss', 'email' => 'boss.'.Str::lower(Str::random(6)).'@goconnectivo.com',
            'password' => 'Admin-12345678', 'role' => 'admin'])->assertCreated()->json('data.id');
        $this->postJson('/api/v1/organizations/'.$org->id.'/memberships', ['user_id' => $adminId, 'role' => 'manager'])->assertCreated();
        $agent = $this->postJson('/api/v1/identity/users', ['name' => 'Real Agent Name', 'email' => 'agent.'.Str::lower(Str::random(6)).'@goconnectivo.com',
            'password' => 'Agent-12345678', 'role' => 'agent', 'organization_id' => $org->id])->assertCreated()->json('data.id');
        $campaign = $this->postJson('/api/v1/organizations/'.$org->id.'/campaigns', ['code' => 'HIDE', 'name' => 'Hide', 'kind' => 'outreach'])->assertCreated()->json('data.id');
        foreach ([$adminId, $agent] as $member) {
            $this->putJson('/api/v1/organizations/'.$org->id.'/campaign-assignments/'.$member, ['campaign_ids' => [$campaign]])->assertOk();
        }
        DB::table('softphone_calls')->insert(['organization_id' => $org->id, 'user_id' => $agent, 'client_ref' => (string) Str::uuid(), 'direction' => 'outbound',
            'number' => '3055550123', 'outcome' => 'completed', 'duration_seconds' => 20, 'started_at' => now(), 'created_at' => now(),
            'disposition_snapshot' => json_encode(['id' => null, 'code' => 'SALE', 'label' => 'Sale'])]);
        DB::table('sessions')->insert(['id' => Str::random(40), 'user_id' => $agent, 'payload' => '', 'last_activity' => time()]);
        $window = '?from='.now()->subDay()->utc()->format('Y-m-d\TH:i:s\Z').'&to='.now()->addDay()->utc()->format('Y-m-d\TH:i:s\Z');
        $history = '/api/v1/organizations/'.$org->id.'/disposition-activity'.$window;
        $realtime = '/api/v1/organizations/'.$org->id.'/monitoring/realtime';
        $numbers = fn () => array_column($this->getJson($history)->assertOk()->json('data'), 'number');
        $agents = fn () => array_column($this->getJson($realtime)->assertOk()->json('data.agents'), 'user');

        // An Admin with default options sees everything.
        $this->asMember(User::find($adminId));
        $this->assertSame(['3055550123'], $numbers());
        $this->assertContains('Real Agent Name', $agents());

        $this->asMember($super);
        $this->putJson('/api/v1/identity/users/'.$adminId.'/settings', ['vicidial' => ['admin_hide_phone_data' => '2_DIGITS', 'realtime_block_user_info' => '1']])->assertOk();
        $this->asMember(User::find($adminId));
        $this->assertSame(['********23'], $numbers(), 'only the last two digits stay');
        $this->assertNotContains('Real Agent Name', $agents());
        $this->assertSame(['***'], array_unique($agents()));

        $this->asMember($super);
        $this->putJson('/api/v1/identity/users/'.$adminId.'/settings', ['vicidial' => ['admin_hide_phone_data' => '1']])->assertOk();
        $this->asMember(User::find($adminId));
        $this->assertSame(['**********'], $numbers());
        $this->getJson('/api/v1/organizations/'.$org->id.'/disposition-activity/export'.$window)->assertForbidden();

        // A Super Admin is never masked, even with the same options saved on their own record.
        $this->asMember($super);
        $this->assertSame(['3055550123'], $numbers());
        $this->assertContains('Real Agent Name', $agents());
    }

    public function test_admin_hide_lead_data_masks_lead_fields_for_an_admin(): void
    {
        [$super, $org] = $this->member();
        $this->asMember($super);
        $adminId = $this->postJson('/api/v1/identity/users', ['name' => 'Boss', 'email' => 'boss.'.Str::lower(Str::random(6)).'@goconnectivo.com',
            'password' => 'Admin-12345678', 'role' => 'admin'])->assertCreated()->json('data.id');
        $this->postJson('/api/v1/organizations/'.$org->id.'/memberships', ['user_id' => $adminId, 'role' => 'manager'])->assertCreated();
        $list = $this->postJson('/api/v1/organizations/'.$org->id.'/lead-lists', ['name' => 'Hidden list', 'fields' => ['phone_number', 'first_name']])->assertCreated()->json('data.id');
        $this->postJson('/api/v1/organizations/'.$org->id.'/lead-lists/'.$list.'/records', ['subject_ref' => 'sub_hide_1', 'provenance' => 'lab',
            'attributes' => ['phone_number' => '3055550177', 'first_name' => 'Maria']])->assertCreated();
        $url = '/api/v1/organizations/'.$org->id.'/lead-lists/'.$list.'/records';
        $attributes = fn () => $this->getJson($url)->assertOk()->json('data.0.attributes');

        $this->asMember(User::find($adminId));
        $this->assertSame('Maria', $attributes()['first_name']);
        $this->asMember($super);
        $this->putJson('/api/v1/identity/users/'.$adminId.'/settings', ['vicidial' => ['admin_hide_lead_data' => '1']])->assertOk();
        $this->asMember(User::find($adminId));
        $this->assertSame('***', $attributes()['first_name']);
        $this->assertSame('sub_hide_1', $this->getJson($url)->json('data.0.subject_ref'), 'the opaque reference stays');
        $this->asMember($super);
        $this->assertSame('Maria', $attributes()['first_name'], 'a Super Admin is never masked');
    }

    public function test_an_agents_call_log_follows_the_call_log_view_override(): void
    {
        [$super, $org] = $this->member();
        $this->asMember($super);
        $agent = User::find($this->postJson('/api/v1/identity/users', ['name' => 'Agent', 'email' => 'agent.'.Str::lower(Str::random(6)).'@goconnectivo.com',
            'password' => 'Agent-12345678', 'role' => 'agent', 'organization_id' => $org->id])->assertCreated()->json('data.id'));
        $settings = app(\App\Modules\Campaigns\CampaignSettings::class);
        $this->assertSame('N', $settings->effective($agent, $org->id)['settings']['hide_call_log_info'] ?? 'N');
        $this->putJson('/api/v1/identity/users/'.$agent->id.'/settings', ['vicidial' => ['agent_call_log_view_override' => 'N']])->assertOk();
        $this->assertSame('Y', $settings->effective($agent->refresh(), $org->id)['settings']['hide_call_log_info']);
        $this->putJson('/api/v1/identity/users/'.$agent->id.'/settings', ['vicidial' => ['agent_call_log_view_override' => 'Y']])->assertOk();
        $this->assertSame('N', $settings->effective($agent->refresh(), $org->id)['settings']['hide_call_log_info']);
    }
}
