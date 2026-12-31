<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Modules\Agents\SoftphoneCall;
use App\Modules\Identity\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class CampaignAgentSettingsTest extends WorkspaceTestCase
{
    public function test_the_softphone_follows_the_vicidial_settings_of_the_members_campaign(): void
    {
        [$super, $org] = $this->member();
        $this->asMember($super);
        $base = '/api/v1/organizations/'.$org->id;
        DB::table('configuration_records')->insert(['organization_id' => $org->id, 'kind' => 'disposition-codes', 'name' => 'Call me later',
            'fields' => json_encode(['code' => 'CBLATER', 'category' => 'Callback', 'position' => 1, 'callback' => 'Yes']), 'version' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $plain = $this->postJson($base.'/campaigns', ['code' => 'PLAIN', 'name' => 'Plain', 'kind' => 'outreach'])->assertCreated()->json('data.id');
        $vici = $this->postJson($base.'/campaigns', ['code' => 'VICI', 'name' => 'Vici', 'kind' => 'outreach', 'options' => ['vicidial' => [
            'scheduled_callbacks' => 'N', 'dispo_max' => '30', 'dispo_max_dispo' => 'DISMX', 'wrapup_seconds' => '10', 'wrapup_message' => 'Breathe',
            'per_call_notes' => 'DISABLED', 'pause_after_each_call' => 'Y']]])->assertCreated()->json('data.id');
        $lead = User::find($this->postJson('/api/v1/identity/users', ['name' => 'Lead', 'email' => 'lead.'.Str::lower(Str::random(6)).'@goconnectivo.com',
            'password' => 'Lead-12345678', 'role' => 'team_lead', 'organization_id' => $org->id])->assertCreated()->json('data.id'));
        $this->putJson($base.'/campaign-assignments/'.$lead->id, ['campaign_ids' => [$plain]])->assertOk();

        // A campaign never saved on the VICIdial screens changes nothing.
        $this->asMember($lead);
        $this->getJson($base.'/softphone/campaign-settings')->assertOk()->assertJsonPath('data.campaign.id', $plain)->assertJsonPath('data.settings', null);
        $this->assertContains('Call me later', array_column($this->getJson($base.'/softphone/dispositions')->json('data'), 'label'));

        $this->asMember($super);
        $this->putJson($base.'/campaign-assignments/'.$lead->id, ['campaign_ids' => [$vici]])->assertOk();
        $this->asMember($lead);
        $settings = $this->getJson($base.'/softphone/campaign-settings')->assertOk()->assertJsonPath('data.campaign.id', $vici)->json('data.settings');
        $this->assertSame(['10', 'Breathe', 'DISABLED', 'Y', '30', 'DISMX'], [$settings['wrapup_seconds'], $settings['wrapup_message'],
            $settings['per_call_notes'], $settings['pause_after_each_call'], $settings['dispo_max'], $settings['dispo_max_dispo']]);
        $this->assertNotContains('Call me later', array_column($this->getJson($base.'/softphone/dispositions')->json('data'), 'label'), 'Scheduled Callbacks N hides callbacks');

        $call = ['client_ref' => (string) Str::uuid(), 'direction' => 'outbound', 'number' => '15550001111', 'outcome' => 'completed',
            'duration_seconds' => 12, 'started_at' => '2026-12-11T09:00:00Z', 'disposition' => null, 'notes' => null, 'transferred_to' => null];
        $this->postJson($base.'/softphone/calls', $call + ['auto_status' => 'HACK'])->assertStatus(422);
        $id = $this->postJson($base.'/softphone/calls', $call + ['auto_status' => 'dismx'])->assertCreated()->assertJsonPath('data.disposition', 'DISMX')->json('data.id');
        $this->assertSame(['id' => null, 'code' => 'DISMX', 'label' => 'DISMX', 'campaign_id' => $vici], SoftphoneCall::findOrFail($id)->disposition_snapshot);

        // A Super Admin is not bound to one campaign.
        $this->asMember($super);
        $this->getJson($base.'/softphone/campaign-settings')->assertOk()->assertJsonPath('data.settings', null);
        // A call transferred to a named number or preset is saved with that name ("D1"): the agent never sees its number.
        $named = ['client_ref' => (string) Str::uuid()] + ['transferred_to' => 'D1'] + $call;
        $this->postJson($base.'/softphone/calls', $named)->assertCreated()->assertJsonPath('data.transferred_to', 'D1');
        $this->postJson($base.'/softphone/calls', ['client_ref' => (string) Str::uuid(), 'transferred_to' => "D1\nX"] + $call)->assertUnprocessable();
        $this->postJson($base.'/softphone/calls', ['client_ref' => (string) Str::uuid(), 'transferred_to' => str_repeat('a', 61)] + $call)->assertUnprocessable();
    }

    public function test_dead_call_settings_reach_the_softphone_with_their_status_and_only_the_campaigns_own_audio(): void
    {
        [$super, $org] = $this->member();
        $this->asMember($super);
        $base = '/api/v1/organizations/'.$org->id;
        $wave = 'RIFF'.pack('V', 36 + 8).'WAVEfmt '.pack('VvvVVvv', 16, 1, 1, 8000, 16000, 2, 16).'data'.pack('V', 8).str_repeat("\x01\x00", 4);
        $clip = DB::table('configuration_records')->insertGetId(['organization_id' => $org->id, 'kind' => 'audio-library', 'name' => 'Customer gone', 'version' => 1,
            'fields' => '{}', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('local_audio_clips')->insert(['record_id' => $clip, 'pcm_wave' => base64_encode($wave)]);
        [, $other] = $this->member();
        $foreign = DB::table('configuration_records')->insertGetId(['organization_id' => $other->id, 'kind' => 'audio-library', 'name' => 'Theirs', 'version' => 1,
            'fields' => '{}', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('local_audio_clips')->insert(['record_id' => $foreign, 'pcm_wave' => base64_encode($wave)]);
        $vici = $this->postJson($base.'/campaigns', ['code' => 'DEAD', 'name' => 'Dead', 'kind' => 'outreach', 'options' => ['vicidial' => [
            'dead_max' => '45', 'dead_max_dispo' => 'DCMX', 'customer_gone_seconds' => '20', 'dead_trigger_action' => 'AUDIO', 'dead_trigger_seconds' => '15',
            'dead_trigger_repeat' => 'REPEAT_AUDIO', 'dead_trigger_filename' => (string) $clip]]])->assertCreated()->json('data.id');
        $agent = User::find($this->postJson('/api/v1/identity/users', ['name' => 'Agent', 'email' => 'dead.'.Str::lower(Str::random(6)).'@goconnectivo.com',
            'password' => 'Agent-12345678', 'role' => 'team_lead', 'organization_id' => $org->id])->assertCreated()->json('data.id'));
        $this->putJson($base.'/campaign-assignments/'.$agent->id, ['campaign_ids' => [$vici]])->assertOk();

        $this->asMember($agent);
        $settings = $this->getJson($base.'/softphone/campaign-settings')->assertOk()->json('data.settings');
        $this->assertSame(['45', 'DCMX', '20', 'AUDIO', '15', 'REPEAT_AUDIO', (string) $clip], [$settings['dead_max'], $settings['dead_max_dispo'], $settings['customer_gone_seconds'],
            $settings['dead_trigger_action'], $settings['dead_trigger_seconds'], $settings['dead_trigger_repeat'], $settings['dead_trigger_filename']]);
        $audio = $this->get($base.'/softphone/dead-call-audio')->assertOk();
        $this->assertSame('audio/wav', $audio->headers->get('Content-Type'));
        $this->assertSame($wave, $audio->getContent());
        // A dead call saved by Dead Call Max Seconds carries the campaign's status.
        $call = ['client_ref' => (string) Str::uuid(), 'direction' => 'outbound', 'number' => '15550001111', 'outcome' => 'completed', 'hangup_party' => 'customer',
            'duration_seconds' => 12, 'started_at' => '2026-12-11T09:00:00Z', 'disposition' => null, 'notes' => null, 'transferred_to' => null];
        $this->postJson($base.'/softphone/calls', $call + ['auto_status' => 'dcmx'])->assertCreated()->assertJsonPath('data.disposition', 'DCMX');

        // Only the campaign's own clip, of its own workspace, and only while the trigger plays audio.
        $this->asMember($super);
        $row = collect($this->getJson($base.'/campaigns?per_page=100')->json('data'))->firstWhere('id', $vici);
        $options = $row['configuration']['options'];
        $options['vicidial']['dead_trigger_filename'] = (string) $foreign;
        $this->patchJson($base.'/campaigns/'.$vici, ['options' => $options, 'expected_revision' => $row['configuration']['revision']])->assertOk();
        $this->asMember($agent);
        $this->get($base.'/softphone/dead-call-audio')->assertNotFound();
        $this->asMember($super);
        $row = collect($this->getJson($base.'/campaigns?per_page=100')->json('data'))->firstWhere('id', $vici);
        $options = $row['configuration']['options'];
        $options['vicidial']['dead_trigger_filename'] = (string) $clip;
        $options['vicidial']['dead_trigger_action'] = 'DISABLED';
        $this->patchJson($base.'/campaigns/'.$vici, ['options' => $options, 'expected_revision' => $row['configuration']['revision']])->assertOk();
        $this->asMember($agent);
        $this->get($base.'/softphone/dead-call-audio')->assertNotFound();
    }

    public function test_manual_dial_filter_limits_manual_calls_to_the_campaigns_lead_lists(): void
    {
        [$super, $org] = $this->member();
        $this->asMember($super);
        $base = '/api/v1/organizations/'.$org->id;
        $campaign = $this->postJson($base.'/campaigns', ['code' => 'MDF', 'name' => 'Filtered', 'kind' => 'outreach', 'options' => ['vicidial' => [
            'manual_dial_filter' => 'DNC_AND_CAMPLISTS', 'pause_max' => '600', 'ready_max_logout' => '900']]])->assertCreated()->json('data.id');
        $mine = DB::table('lead_lists')->insertGetId(['organization_id' => $org->id, 'name' => 'Campaign list', 'fields' => '[]']);
        $other = DB::table('lead_lists')->insertGetId(['organization_id' => $org->id, 'name' => 'Other list', 'fields' => '[]']);
        DB::table('configuration_records')->insert(['organization_id' => $org->id, 'kind' => 'list-preferences', 'name' => (string) $mine,
            'fields' => json_encode(['campaign_id' => $campaign]), 'version' => 1, 'created_at' => now(), 'updated_at' => now()]);
        foreach ([[$mine, '3055550101'], [$other, '3055550202']] as [$list, $phone]) {
            DB::table('lead_records')->insert(['organization_id' => $org->id, 'list_id' => $list, 'subject_ref' => 'sub_'.Str::lower(Str::random(8)),
                'attributes' => json_encode(['phone_number' => $phone]), 'provenance' => 'lab']);
        }
        $lead = User::find($this->postJson('/api/v1/identity/users', ['name' => 'Dialer', 'email' => 'dialer.'.Str::lower(Str::random(6)).'@goconnectivo.com',
            'password' => 'Lead-12345678', 'role' => 'team_lead', 'organization_id' => $org->id])->assertCreated()->json('data.id'));
        $this->putJson($base.'/campaign-assignments/'.$lead->id, ['campaign_ids' => [$campaign]])->assertOk();

        $settings = app(\App\Modules\Campaigns\CampaignSettings::class);
        $this->assertNull($settings->manualDialRefusal($lead, $org->id, '13055550101'), 'a number in the campaign list may be dialed');
        $this->assertNotNull($settings->manualDialRefusal($lead, $org->id, '3055550202'), 'a number only in another list is refused');
        $this->assertNotNull($settings->manualDialRefusal($lead, $org->id, '3055559999'));
        $this->assertNull($settings->manualDialRefusal($super, $org->id, '3055559999'), 'no campaign filter for a Super Admin');
        // Agent screen counters: off until the campaign shows them.
        $this->asMember($lead);
        $this->getJson($base.'/softphone/agent-stats')->assertOk()->assertJsonPath('data.calls_today', null)->assertJsonPath('data.queue_count', 0);
        $this->asMember($super);
        $row = collect($this->getJson($base.'/campaigns?per_page=100')->json('data'))->firstWhere('id', $campaign);
        $options = $row['configuration']['options'];
        $options['vicidial'] += ['agent_screen_time_display' => 'ENABLED_FULL', 'agent_display_dialable_leads' => 'Y', 'display_queue_count' => 'N'];
        $this->patchJson($base.'/campaigns/'.$campaign, ['expected_revision' => $row['configuration']['revision'], 'options' => $options])->assertOk();
        // "Dialable" counts leads a rehearsal may really use: this one has consent, the second list's lead is not in the campaign.
        $subject = (string) DB::table('lead_records')->where('list_id', $mine)->value('subject_ref');
        DB::table('consent_records')->insert(['organization_id' => $org->id, 'subject_ref' => $subject, 'scope' => 'outbound', 'source' => 'lab', 'evidence_ref' => 'ev_'.Str::random(6),
            'granted_at' => now()->subHour(), 'expires_at' => now()->addDay(), 'retention_review_at' => now()->addDay()]);
        $this->asMember($lead);
        $this->assertSame(1, $this->getJson($base.'/softphone/agent-stats')->assertOk()->json('data.dialable_leads'), 'a NEW lead with consent in the campaign list is dialable');
        foreach ([30, 90] as $seconds) {
            DB::table('softphone_calls')->insert(['organization_id' => $org->id, 'user_id' => $lead->id, 'client_ref' => (string) Str::uuid(), 'direction' => 'outbound',
                'number' => '3055550101', 'outcome' => 'completed', 'duration_seconds' => $seconds, 'started_at' => now(), 'created_at' => now()]);
        }
        $this->asMember($lead);
        $stats = $this->getJson($base.'/softphone/agent-stats')->assertOk()->json('data');
        // The lead was called twice, so it is no longer NEW and the default Dial Statuses no longer offer it.
        $this->assertSame(['calls_today' => 2, 'talk_seconds_today' => 120, 'average_talk_seconds' => 60, 'queue_count' => null, 'dialable_leads' => 0], $stats);
        $this->getJson($base.'/softphone/campaign-settings')->assertOk()->assertJsonPath('data.settings.pause_max', '600')
            ->assertJsonPath('data.settings.ready_max_logout', '900')->assertJsonPath('data.settings.manual_dial_filter', 'DNC_AND_CAMPLISTS');
    }
}
