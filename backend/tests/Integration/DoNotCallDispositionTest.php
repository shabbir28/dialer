<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Modules\Workspace\ConfigurationRecord;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class DoNotCallDispositionTest extends WorkspaceTestCase
{
    public function test_a_do_not_call_disposition_keeps_the_call_in_history_and_stops_the_number_from_being_dialed_again(): void
    {
        [$super, $org] = $this->member();
        $this->asMember($super);
        $base = '/api/v1/organizations/'.$org->id;
        DB::table('carrier_assets')->insert(['organization_id' => $org->id, 'code' => 'EP1', 'kind' => 'endpoint', 'name' => 'Phone']);
        ConfigurationRecord::forceCreate(['organization_id' => $org->id, 'kind' => 'extension-profiles', 'name' => 'Softphone 1001', 'version' => 1,
            'fields' => ['assigned_user_id' => $super->id, 'softphone' => 'Yes', 'status' => 'Active', 'number' => '1001', 'asset_code' => 'EP1']]);
        $dnc = $this->postJson($base.'/configuration/disposition-codes', ['name' => 'Do Not Call', 'fields' => ['category' => 'Do not call', 'position' => 1, 'code' => 'DNC']])->assertCreated()->json('data.id');
        $plain = $this->postJson($base.'/configuration/disposition-codes', ['name' => 'No answer', 'fields' => ['category' => 'No contact', 'position' => 2, 'code' => 'NA']])->assertCreated()->json('data.id');
        $save = fn (string $number, int $disposition) => $this->postJson($base.'/softphone/calls', ['client_ref' => (string) Str::uuid(), 'direction' => 'outbound',
            'number' => $number, 'outcome' => 'completed', 'duration_seconds' => 12, 'started_at' => '2026-12-15T09:00:00Z', 'disposition' => null,
            'disposition_id' => $disposition, 'notes' => null, 'transferred_to' => null]);

        $save('+15550100101', $plain)->assertCreated();
        $this->assertDatabaseMissing('dnc_numbers', ['organization_id' => $org->id, 'phone' => '15550100101']);
        $this->postJson($base.'/softphone/dial', ['destination' => '+15550100101'])->assertOk()->assertJsonPath('data.eligibility.reason', 'manual_unlisted'); // not suppressed: a manual dial may call a number that is on no list

        // The lead that carries the number is suppressed as well, so callbacks and the lead queue never offer it again.
        $list = DB::table('lead_lists')->insertGetId(['organization_id' => $org->id, 'name' => 'DNC list', 'fields' => '{}']);
        DB::table('lead_records')->insert(['organization_id' => $org->id, 'list_id' => $list, 'subject_ref' => 'lead-dnc-1', 'attributes' => json_encode(['phone_number' => '(555) 010-0102']), 'provenance' => 'lab']);
        DB::table('lead_records')->insert(['organization_id' => $org->id, 'list_id' => $list, 'subject_ref' => 'lead-other-1', 'attributes' => json_encode(['phone_number' => '5550100999']), 'provenance' => 'lab']);
        $save('+15550100102', $dnc)->assertCreated()->assertJsonPath('data.disposition_label', 'Do Not Call');
        $this->assertDatabaseHas('dnc_numbers', ['organization_id' => $org->id, 'phone' => '15550100102', 'campaign_id' => null]);
        $this->assertDatabaseHas('identity_audit_events', ['action' => 'compliance.dnc.added_by_disposition']);
        $this->postJson($base.'/softphone/dial', ['destination' => '+15550100102'])->assertUnprocessable()->assertSee('suppressed'); // refused outright, never handed to the call server
        $this->getJson($base.'/call-history')->assertOk()->assertJsonFragment(['disposition_label' => 'Do Not Call']);

        $this->assertTrue(DB::table('contact_suppressions')->where('organization_id', $org->id)->where('subject_ref', 'lead-dnc-1')->where('source', 'dnc_disposition')->exists());
        $this->assertFalse(DB::table('contact_suppressions')->where('organization_id', $org->id)->where('subject_ref', 'lead-other-1')->exists());
        // A Do not call disposition made for one campaign is offered in every campaign.
        $campaign = DB::table('campaigns')->insertGetId(['organization_id' => $org->id, 'code' => 'DNCX', 'name' => 'Elsewhere', 'kind' => 'outreach', 'created_at' => now(), 'updated_at' => now()]);
        $scoped = $this->postJson($base.'/configuration/disposition-codes', ['name' => 'DNC scoped', 'fields' => ['category' => 'Do not call', 'position' => 3, 'code' => 'DNC2', 'campaign_id' => $campaign]])->json('data.id');
        $offered = \App\Modules\Agents\SoftphoneDispositions::available($org->id, true, false, [999999])->pluck('configuration_records.id')->all();
        $this->assertContains($scoped, $offered);
        $save('+15550100102', $dnc)->assertCreated(); // saving it again does not duplicate the DNC row
        self::assertSame(1, DB::table('dnc_numbers')->where('organization_id', $org->id)->where('phone', '15550100102')->whereNull('campaign_id')->count());
    }

    public function test_an_agents_do_not_call_goes_on_the_dnc_list_of_the_agents_campaign_as_well(): void
    {
        [$super, $org] = $this->member();
        $this->asMember($super);
        $base = '/api/v1/organizations/'.$org->id;
        $campaign = DB::table('campaigns')->insertGetId(['organization_id' => $org->id, 'code' => 'DNCW', 'name' => 'Wise', 'kind' => 'outreach', 'created_at' => now(), 'updated_at' => now()]);
        $other = DB::table('campaigns')->insertGetId(['organization_id' => $org->id, 'code' => 'DNCO', 'name' => 'Other', 'kind' => 'outreach', 'created_at' => now(), 'updated_at' => now()]);
        $agent = \App\Modules\Identity\User::create(['name' => 'Agent', 'email' => Str::uuid().'@goconnectivo.com', 'password' => 'Agent-Pass-12345', 'platform_role' => 'agent'])->refresh();
        DB::table('organization_memberships')->insert(['organization_id' => $org->id, 'user_id' => $agent->id, 'role' => 'manager']);
        DB::table('campaign_assignments')->insert(['organization_id' => $org->id, 'user_id' => $agent->id, 'campaign_id' => $campaign]);
        DB::table('carrier_assets')->insert(['organization_id' => $org->id, 'code' => 'EP1', 'kind' => 'endpoint', 'name' => 'Phone']);
        ConfigurationRecord::forceCreate(['organization_id' => $org->id, 'kind' => 'extension-profiles', 'name' => 'Softphone 1002', 'version' => 1,
            'fields' => ['assigned_user_id' => $agent->id, 'softphone' => 'Yes', 'status' => 'Active', 'number' => '1002', 'asset_code' => 'EP1']]);
        $dnc = $this->postJson($base.'/configuration/disposition-codes', ['name' => 'Do Not Call', 'fields' => ['category' => 'Do not call', 'position' => 1, 'code' => 'DNC']])->assertCreated()->json('data.id');
        $this->asMember($agent);
        $this->postJson($base.'/softphone/calls', ['client_ref' => (string) Str::uuid(), 'direction' => 'outbound', 'number' => '+15550100401', 'outcome' => 'completed', 'duration_seconds' => 9,
            'started_at' => '2026-12-15T09:00:00Z', 'disposition' => null, 'disposition_id' => $dnc, 'notes' => null, 'transferred_to' => null])->assertCreated();
        $this->assertDatabaseHas('dnc_numbers', ['organization_id' => $org->id, 'phone' => '15550100401', 'campaign_id' => null]);
        $this->assertDatabaseHas('dnc_numbers', ['organization_id' => $org->id, 'phone' => '15550100401', 'campaign_id' => $campaign]);
        $this->assertDatabaseMissing('dnc_numbers', ['organization_id' => $org->id, 'phone' => '15550100401', 'campaign_id' => $other]);
    }

    public function test_call_history_reports_who_hung_up_for_the_qa_review(): void
    {
        [$super, $org] = $this->member();
        $this->asMember($super);
        $base = '/api/v1/organizations/'.$org->id;
        DB::table('carrier_assets')->insert(['organization_id' => $org->id, 'code' => 'EP1', 'kind' => 'endpoint', 'name' => 'Phone']);
        ConfigurationRecord::forceCreate(['organization_id' => $org->id, 'kind' => 'extension-profiles', 'name' => 'Softphone 1001', 'version' => 1,
            'fields' => ['assigned_user_id' => $super->id, 'softphone' => 'Yes', 'status' => 'Active', 'number' => '1001', 'asset_code' => 'EP1']]);
        $body = fn (string $party) => ['client_ref' => (string) Str::uuid(), 'direction' => 'outbound', 'number' => '+15550100301', 'outcome' => 'completed',
            'duration_seconds' => 42, 'started_at' => '2026-12-15T09:00:00Z', 'disposition' => null, 'notes' => null, 'transferred_to' => null, 'hangup_party' => $party];
        $this->postJson($base.'/softphone/calls', $body('customer'))->assertCreated()->assertJsonPath('data.hangup_party', 'customer');
        $this->postJson($base.'/softphone/calls', $body('nobody'))->assertUnprocessable();
        $this->postJson($base.'/softphone/calls', $body('agent'))->assertCreated();

        $rows = collect($this->getJson($base.'/call-history')->assertOk()->json('data'));
        $this->assertEqualsCanonicalizing(['agent', 'customer'], $rows->pluck('hangup_party')->all());
    }
}
