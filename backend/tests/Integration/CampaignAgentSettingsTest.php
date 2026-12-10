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
    }
}
