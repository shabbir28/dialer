<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Modules\Identity\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Campaign settings that restrict what an agent may do: manual call time check, manual daily limit, lead search, recording. */
final class CampaignManualControlsTest extends WorkspaceTestCase
{
    /** @return array{0: User, 1: User, 2: int, 3: string} Super Admin, agent working the campaign, organization, base url */
    private function agent(array $vicidial, string $role = 'team_lead'): array
    {
        [$super, $org] = $this->member();
        $this->asMember($super);
        $base = '/api/v1/organizations/'.$org->id;
        $campaign = $this->postJson($base.'/campaigns', ['code' => 'CTL', 'name' => 'Controls', 'kind' => 'outreach', 'options' => ['vicidial' => $vicidial]])->assertCreated()->json('data.id');
        if ($role === 'admin') {
            $agent = User::create(['email' => Str::uuid().'@example.test', 'name' => 'Viewer admin', 'password' => Str::random(36), 'platform_role' => 'admin'])->refresh();
            DB::table('organization_memberships')->insert(['organization_id' => $org->id, 'user_id' => $agent->id, 'role' => 'viewer']);
        } else {
            $agent = User::find($this->postJson('/api/v1/identity/users', ['name' => 'Agent', 'email' => 'agent.'.Str::lower(Str::random(6)).'@goconnectivo.com',
                'password' => 'Lead-12345678', 'role' => $role, 'organization_id' => $org->id])->assertCreated()->json('data.id'));
        }
        $this->putJson($base.'/campaign-assignments/'.$agent->id, ['campaign_ids' => [$campaign]])->assertOk();

        return [$super, $agent, $org->id, $base];
    }

    public function test_manual_dial_call_time_check_and_the_manual_daily_limit(): void
    {
        Carbon::setTestNow('2026-12-14 15:00:00 UTC');   // 09:00 Central, 07:00 Pacific
        try {
            [$super, $agent, $org] = $this->agent(['manual_dial_call_time_check' => 'ENABLED', 'local_call_time' => 'OFFICE', 'daily_limit_manual' => 'COUNT_AND_RESTRICT', 'daily_call_count_limit' => '2']);
            DB::table('call_times')->insert(['organization_id' => $org, 'kind' => 'call', 'code' => 'OFFICE', 'name' => 'Office', 'default_start' => 900, 'default_stop' => 1700,
                'days' => '{}', 'state_rules' => '[]', 'holiday_rules' => '[]', 'revision' => 1, 'created_at' => now(), 'updated_at' => now()]);
            $list = DB::table('lead_lists')->insertGetId(['organization_id' => $org, 'name' => 'L', 'fields' => '[]']);
            foreach ([['2145550001', 'TX'], ['3105550002', 'CA']] as [$phone, $state]) {
                DB::table('lead_records')->insert(['organization_id' => $org, 'list_id' => $list, 'subject_ref' => 'sub_'.Str::lower(Str::random(8)),
                    'attributes' => json_encode(['phone_number' => $phone, 'state' => $state]), 'provenance' => 'lab']);
            }
            $settings = app(\App\Modules\Campaigns\CampaignSettings::class);
            $this->assertNull($settings->manualDialRefusal($agent, $org, '2145550001'), '09:00 in Texas is inside the call time');
            $this->assertStringContainsString('call time', (string) $settings->manualDialRefusal($agent, $org, '3105550002'), '07:00 in California is outside it');
            $this->assertNull($settings->manualDialRefusal($super, $org, '3105550002'), 'a Super Admin is not bound to a campaign');

            foreach ([1, 2] as $_) {
                DB::table('call_control_actions')->insert(['organization_id' => $org, 'call_id' => null, 'operation' => 'click-to-call', 'mode' => 'mock',
                    'parameters' => json_encode(['destination' => '2145550001', 'source' => 'softphone']), 'key_id' => null, 'created_at' => now()]);
            }
            $this->assertStringContainsString('2 times today', (string) $settings->manualDialRefusal($agent, $org, '2145550001'));
            Carbon::setTestNow('2026-12-15 15:00:00 UTC');
            $this->assertNull($settings->manualDialRefusal($agent, $org, '2145550001'), 'a new day starts the count again');
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_manual_dial_override_and_the_new_agent_screen_settings_reach_the_softphone(): void
    {
        [, $blocked, $org, $base] = $this->agent(['manual_dial_override' => 'DISABLE_ALL', 'timer_action' => 'MESSAGE_ONLY', 'timer_action_seconds' => '90', 'timer_action_message' => 'Offer the upgrade',
            'agent_clipboard_copy' => 'phone_number', 'script_top_dispo' => 'Y', 'pause_max_exceptions' => 'LUNCH', 'pause_after_next_call' => 'ENABLED', 'comments_dispo_screen' => 'REPLACE_CALL_NOTES', 'status_display_fields' => 'NAME_CALLID_LEADID', 'comments_callback_screen' => 'REPLACE_CB_NOTES', 'comments_all_tabs' => 'ENABLED']);
        $this->asMember($blocked);
        $this->getJson($base.'/softphone/campaign-settings')->assertOk()->assertJsonPath('data.settings.manual_dial_allowed', 'N')->assertJsonPath('data.settings.timer_action_message', 'Offer the upgrade')
            ->assertJsonPath('data.settings.agent_clipboard_copy', 'phone_number')->assertJsonPath('data.settings.pause_max_exceptions', 'LUNCH')->assertJsonPath('data.settings.comments_dispo_screen', 'REPLACE_CALL_NOTES')->assertJsonPath('data.settings.status_display_fields', 'NAME_CALLID_LEADID')
            ->assertJsonPath('data.settings.comments_callback_screen', 'REPLACE_CB_NOTES')->assertJsonPath('data.settings.comments_all_tabs', 'ENABLED');
        $this->assertStringContainsString('turned off', (string) app(\App\Modules\Campaigns\CampaignSettings::class)->manualDialRefusal($blocked, $org, '2145550001'));
        [, $open, $org2] = $this->agent(['manual_dial_override' => 'NONE']);
        $this->assertNull(app(\App\Modules\Campaigns\CampaignSettings::class)->manualDialRefusal($open, $org2, '2145550001'));
    }

    public function test_an_agent_of_a_user_group_follows_the_campaigns_manual_dial_override_unless_the_group_sets_its_own(): void
    {
        [$super, $org] = $this->member();
        $this->asMember($super);
        $base = '/api/v1/organizations/'.$org->id;
        $campaign = $this->postJson($base.'/campaigns', ['code' => 'MDO', 'name' => 'Medicare', 'kind' => 'outreach', 'options' => ['vicidial' => ['manual_dial_override' => 'DISABLE_ALL']]])
            ->assertCreated()->json('data.id');
        $group = $this->postJson($base.'/campaigns', ['code' => 'MDO-G', 'name' => 'Jr verifier', 'kind' => 'outreach', 'parent_id' => $campaign,
            'options' => ['vicidial' => ['manual_dial_override' => 'NONE']]])->assertCreated()->json('data.id');
        $agent = User::find($this->postJson('/api/v1/identity/users', ['name' => 'Group agent', 'email' => 'group.'.Str::lower(Str::random(6)).'@goconnectivo.com',
            'password' => 'Lead-12345678', 'role' => 'team_lead', 'organization_id' => $org->id])->assertCreated()->json('data.id'));
        // The agent works in the group only, as every production agent does.
        $this->putJson($base.'/campaign-assignments/'.$agent->id, ['campaign_ids' => [$group]])->assertOk();
        $settings = app(\App\Modules\Campaigns\CampaignSettings::class);

        $this->asMember($agent);
        $this->getJson($base.'/softphone/campaign-settings')->assertOk()->assertJsonPath('data.settings.manual_dial_allowed', 'N')
            ->assertJsonPath('data.settings.manual_dial_off', 'campaign');
        $this->assertSame('Manual dialing is turned off for your campaign.', $settings->manualDialRefusal($agent, $org->id, '2145550001'));

        // The group's own choice wins over its campaign's.
        $this->asMember($super);
        $row = collect($this->getJson($base.'/campaigns?per_page=100')->json('data'))->firstWhere('id', $group);
        $options = $row['configuration']['options'];
        $options['vicidial']['manual_dial_override'] = 'ALLOW_ALL';
        $this->patchJson($base.'/campaigns/'.$group, ['expected_revision' => $row['configuration']['revision'], 'options' => $options])->assertOk();
        $this->asMember($agent);
        $this->getJson($base.'/softphone/campaign-settings')->assertOk()->assertJsonPath('data.settings.manual_dial_allowed', 'Y')->assertJsonPath('data.settings.manual_dial_off', '');
        $this->assertNull($settings->manualDialRefusal($agent, $org->id, '2145550001'));
    }

    public function test_manual_dial_prefix_wins_over_the_campaign_dial_prefix_and_the_untouched_9_adds_nothing(): void
    {
        $prefix = \App\Modules\Campaigns\CampaignSettings::dialPrefix(...);
        $this->assertSame('', $prefix(['dial_prefix' => '9', 'manual_dial_prefix' => '']), 'the default 9 is not a choice');
        $this->assertSame('', $prefix([]));
        $this->assertSame('011', $prefix(['dial_prefix' => '011', 'manual_dial_prefix' => '']));
        $this->assertSame('8', $prefix(['dial_prefix' => '011', 'manual_dial_prefix' => '8']));
        $this->assertSame('9', $prefix(['dial_prefix' => '1', 'manual_dial_prefix' => '9']), 'an explicit manual prefix is kept');
        $this->assertSame('81', $prefix(['dial_prefix' => '', 'manual_dial_prefix' => '8 (1)x']), 'only dialable characters survive');

        [, $agent, , $base] = $this->agent(['dial_prefix' => '011', 'manual_dial_prefix' => '']);
        $this->asMember($agent);
        $this->getJson($base.'/softphone/campaign-settings')->assertOk()->assertJsonPath('data.settings.dial_prefix', '011')->assertJsonPath('data.settings.manual_dial_prefix', '');
    }

    public function test_recording_and_transfer_presets_follow_the_campaign(): void
    {
        [, $never, , $base] = $this->agent(['campaign_recording' => 'NEVER']);
        $this->asMember($never);
        $this->getJson($base.'/softphone/campaign-settings')->assertOk()->assertJsonPath('data.settings.recording_allowed', 'N')->assertJsonPath('data.settings.campaign_recording', 'NEVER');
        $this->postJson($base.'/softphone/recording', ['action' => 'pause'])->assertForbidden();

        [, $open, , $openBase] = $this->agent(['campaign_recording' => 'ONDEMAND', 'enable_xfer_presets' => 'ENABLED', 'xferconf_a_number' => '8300']);
        $this->asMember($open);
        $this->getJson($openBase.'/softphone/campaign-settings')->assertOk()->assertJsonPath('data.settings.recording_allowed', 'Y')
            ->assertJsonPath('data.settings.xferconf_a_number', '8300')->assertJsonPath('data.settings.enable_xfer_presets', 'ENABLED');
    }

    public function test_the_agent_screen_shows_the_lead_with_the_campaigns_screen_labels(): void
    {
        [$super, $agent, $org, $base] = $this->agent(['screen_labels' => 'SPANISH', 'disable_alter_custphone' => 'N']);
        $this->asMember($super);
        $this->postJson($base.'/admin/screen-labels', ['code' => 'SPANISH', 'settings' => ['label_name' => 'Spanish', 'label_first_name' => 'Nombre', 'label_city' => 'Ciudad']])->assertCreated();
        $campaign = DB::table('campaigns')->where('organization_id', $org)->value('id');
        $mine = DB::table('lead_lists')->insertGetId(['organization_id' => $org, 'name' => 'Mine', 'fields' => '[]']);
        $other = DB::table('lead_lists')->insertGetId(['organization_id' => $org, 'name' => 'Other', 'fields' => '[]']);
        DB::table('configuration_records')->insert(['organization_id' => $org, 'kind' => 'list-preferences', 'name' => (string) $mine, 'fields' => json_encode(['campaign_id' => $campaign]), 'version' => 1, 'created_at' => now(), 'updated_at' => now()]);
        foreach ([[$mine, '3055550101', 'Ana', 'Miami'], [$other, '3055550202', 'Bob', 'Tampa']] as [$list, $phone, $first, $city]) {
            DB::table('lead_records')->insert(['organization_id' => $org, 'list_id' => $list, 'subject_ref' => 'sub_'.Str::lower(Str::random(8)),
                'attributes' => json_encode(['phone_number' => $phone, 'first_name' => $first, 'city' => $city, 'comments' => 'Call after 5']), 'provenance' => 'lab']);
        }
        $this->asMember($agent);
        $lead = $this->getJson($base.'/softphone/lead?number=%2B1%20(305)%20555-0101')->assertOk()->json('data.lead');
        $this->assertSame('Mine', $lead['list_name']);
        $fields = collect($lead['fields'])->pluck('label', 'key');
        $this->assertSame('Nombre', $fields['first_name']);
        $this->assertSame('Ciudad', $fields['city']);
        $this->assertSame('Comments', $fields['comments'], 'a label the screen did not change keeps its default');
        $this->assertContains('phone_number', $fields->keys()->all());
        $this->getJson($base.'/softphone/lead?number=3055550202')->assertOk()->assertJsonPath('data.lead', null);   // a list outside the campaign
        $this->getJson($base.'/softphone/lead?number=bad')->assertStatus(422);

        $this->asMember($super);
        $row = collect($this->getJson($base.'/campaigns?per_page=100')->json('data'))->firstWhere('id', $campaign);
        $options = $row['configuration']['options'];
        $options['vicidial']['disable_alter_custphone'] = 'HIDE';
        $this->patchJson($base.'/campaigns/'.$campaign, ['expected_revision' => $row['configuration']['revision'], 'options' => $options])->assertOk();
        $this->asMember($agent);
        $this->assertNotContains('phone_number', collect($this->getJson($base.'/softphone/lead?number=3055550101')->json('data.lead.fields'))->pluck('key')->all(), 'Phone Hide');
    }
}
