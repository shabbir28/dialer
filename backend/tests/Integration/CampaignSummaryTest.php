<?php

declare(strict_types=1);

namespace Tests\Integration;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class CampaignSummaryTest extends WorkspaceTestCase
{
    public function test_each_campaign_shows_its_dial_settings_and_dialable_leads(): void
    {
        [$admin, $organization] = $this->member();
        $this->asMember($admin);
        $org = $organization->id;
        $campaign = $this->postJson('/api/v1/organizations/'.$org.'/campaigns', ['code' => 'S'.Str::upper(Str::random(5)), 'name' => 'Summary', 'kind' => 'outreach',
            'options' => ['vicidial' => ['dial_method' => 'RATIO', 'auto_dial_level' => '2.5', 'hopper_level' => '1', 'dial_statuses' => 'NEW -']]])->assertCreated()->json('data.id');
        $list = DB::table('lead_lists')->insertGetId(['organization_id' => $org, 'name' => 'L', 'fields' => '[]']);
        DB::table('configuration_records')->insert(['organization_id' => $org, 'kind' => 'list-preferences', 'name' => (string) $list, 'fields' => json_encode(['campaign_id' => $campaign]),
            'version' => 1, 'created_at' => now(), 'updated_at' => now()]);
        foreach (['2145550001', '2145550002'] as $phone) {
            $lead = DB::table('lead_records')->insertGetId(['organization_id' => $org, 'list_id' => $list, 'subject_ref' => 'sub_'.Str::lower(Str::random(10)),
                'attributes' => json_encode(['phone_number' => $phone]), 'provenance' => 'lab']);
        }
        // The hopper shows the leads it really holds (the auto dialer loads them).
        DB::table('dial_hopper')->insert(['organization_id' => $org, 'campaign_id' => $campaign, 'lead_record_id' => $lead, 'list_id' => $list]);
        $url = '/api/v1/organizations/'.$org.'/monitoring/campaign-summary';
        $row = $this->getJson($url)->assertOk()->json('data.campaigns.0');
        $this->assertSame('Summary', $row['name']);
        $this->assertSame('RATIO', $row['settings']['dial_method']);
        $this->assertSame('2.5', $row['settings']['dial_level']);
        $this->assertSame(2, $row['dialable_leads']);
        $this->assertSame(1, $row['leads_in_hopper']);
        $this->getJson($url.'?mode=manual')->assertOk()->assertJsonCount(0, 'data.campaigns');
        $this->getJson($url.'?mode=auto')->assertOk()->assertJsonCount(1, 'data.campaigns');
        $this->getJson($url.'?mode=nope')->assertStatus(422);
    }
}
