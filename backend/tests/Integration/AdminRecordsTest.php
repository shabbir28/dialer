<?php

declare(strict_types=1);

namespace Tests\Integration;

use Illuminate\Support\Facades\DB;

final class AdminRecordsTest extends WorkspaceTestCase
{
    private int $org;

    private function boot(string $role = 'owner'): void
    {
        [$user, $organization] = $this->member($role);
        $this->org = $organization->id;
        $this->asMember($user);
    }

    private function url(string $tail = ''): string
    {
        return '/api/v1/organizations/'.$this->org.'/admin/'.$tail;
    }

    public function test_phones_are_created_changed_and_deleted_with_their_secrets_kept_server_side(): void
    {
        $this->boot();
        $created = $this->postJson($this->url('phones'), ['code' => '2001', 'settings' => ['fullname' => 'Ext 2001', 'protocol' => 'SIP', 'pass' => 'S3cret-pass', 'dialplan_number' => '2001']])
            ->assertCreated()->assertJsonPath('data.name', 'Ext 2001')->assertJsonPath('data.settings.pass', '')->assertJsonPath('data.secrets_set.0', 'pass')->json('data');
        $this->assertStringNotContainsString('S3cret-pass', json_encode($created));
        $stored = DB::table('admin_records')->where('code', '2001')->first();
        $this->assertStringNotContainsString('S3cret-pass', $stored->settings.$stored->secrets);
        $this->postJson($this->url('phones'), ['code' => '2001', 'settings' => []])->assertStatus(422);
        $this->postJson($this->url('phones'), ['code' => 'bad code!', 'settings' => []])->assertStatus(422);
        $this->postJson($this->url('phones'), ['code' => '2002', 'settings' => ['protocol' => 'CARRIERPIGEON']])->assertStatus(422);
        $this->postJson($this->url('phones'), ['code' => '2003', 'settings' => ['not_a_setting' => 'x']])->assertStatus(422);

        $this->putJson($this->url('phones/2001'), ['expected_revision' => 1, 'settings' => ['fullname' => 'Renamed', 'pass' => '']])->assertOk()
            ->assertJsonPath('data.name', 'Renamed')->assertJsonPath('data.revision', 2)->assertJsonPath('data.secrets_set.0', 'pass');
        $this->putJson($this->url('phones/2001'), ['expected_revision' => 1, 'settings' => []])->assertStatus(409);
        $this->putJson($this->url('phones/2001'), ['expected_revision' => 2, 'settings' => [], 'clear_secrets' => ['pass']])->assertOk()->assertJsonPath('data.secrets_set', []);
        $this->getJson($this->url('phones'))->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.summary.fullname', 'Renamed');
        $this->getJson($this->url('phones?search=zzz'))->assertJsonCount(0, 'data');
        $this->deleteJson($this->url('phones/2001'))->assertOk();
        $this->getJson($this->url('phones/2001'))->assertStatus(404);
    }

    public function test_carriers_and_servers_and_a_server_in_use_is_kept(): void
    {
        $this->boot();
        $this->postJson($this->url('servers'), ['code' => 'DIALER1', 'settings' => ['server_description' => 'Dialer', 'server_ip' => '10.0.0.5', 'active' => 'Y']])->assertCreated();
        $this->postJson($this->url('carriers'), ['code' => 'TRUNK1', 'settings' => ['carrier_name' => 'Trunk', 'server_ip' => '10.0.0.5', 'account_entry' => "[trunk]\nsecret=abc", 'protocol' => 'SIP']])
            ->assertCreated()->assertJsonPath('data.settings.account_entry', '')->assertJsonPath('data.secrets_set.0', 'account_entry');
        $this->deleteJson($this->url('servers/DIALER1'))->assertStatus(422);
        $this->deleteJson($this->url('carriers/TRUNK1'))->assertOk();
        $this->deleteJson($this->url('servers/DIALER1'))->assertOk();
    }

    public function test_system_settings_start_from_the_defaults_and_are_saved_with_a_revision(): void
    {
        $this->boot();
        $first = $this->getJson($this->url('system-settings'))->assertOk()->assertJsonPath('data.revision', 0)->json('data');
        $this->assertArrayHasKey('enable_languages', $first['settings']);
        $this->putJson($this->url('system-settings'), ['expected_revision' => 0, 'settings' => ['enable_languages' => '1']])->assertOk()->assertJsonPath('data.revision', 1)->assertJsonPath('data.settings.enable_languages', '1');
        $this->putJson($this->url('system-settings'), ['expected_revision' => 0, 'settings' => []])->assertStatus(409);
        $this->putJson($this->url('system-settings'), ['expected_revision' => 1, 'settings' => ['enable_languages' => 'maybe']])->assertStatus(422);
        $this->getJson($this->url('system-settings'))->assertJsonPath('data.settings.enable_languages', '1');
    }

    public function test_a_viewer_reads_but_cannot_change_and_workspaces_are_separate(): void
    {
        $this->boot();
        $this->postJson($this->url('phones'), ['code' => '2001', 'settings' => []])->assertCreated();
        [$viewer, $other] = $this->member('viewer');
        $this->asMember($viewer);
        $this->getJson('/api/v1/organizations/'.$other->id.'/admin/phones')->assertOk()->assertJsonCount(0, 'data');
        $this->postJson('/api/v1/organizations/'.$other->id.'/admin/phones', ['code' => '9', 'settings' => []])->assertForbidden();
        $this->getJson($this->url('phones'))->assertStatus(404);
    }

    public function test_the_other_admin_screens_store_and_validate_their_settings(): void
    {
        $this->boot();
        $cases = [
            'shifts' => ['24HR', ['shift_name' => '24 hours', 'shift_length' => '24:00', 'report_option' => 'Y']],
            'conf-templates' => ['SIPX', ['template_name' => 'Generic', 'template_contents' => "type=friend\nhost=dynamic"]],
            'conferences' => ['8600001', ['server_ip' => '10.0.0.1']],
            'screen-labels' => ['LBL1', ['label_name' => 'Labels', 'label_title' => 'Mr']],
            'screen-colors' => ['green', ['colors_name' => 'Green', 'menu_background' => 'AABBCC']],
            'system-statuses' => ['XX', ['status_name' => 'Test status', 'sale' => 'Y']],
            'status-groups' => ['SG1', ['status_group_notes' => 'notes', 'statuses' => "A,Answered,Y"]],
            'cid-groups' => ['CG1', ['cid_group_notes' => 'notes', 'cid_group_type' => 'STATE']],
            'voicemail' => ['1234', ['fullname' => 'Box', 'pass' => 'pin123', 'active' => 'Y']],
            'music-on-hold' => ['default', ['moh_name' => 'Default', 'files' => 'a.wav']],
            'vm-message-groups' => ['VG1', ['leave_vm_message_group_notes' => 'x', 'active' => 'Y']],
            'settings-containers' => ['CONT1', ['container_notes' => 'x', 'container_type' => 'OTHER', 'container_entry' => 'a=b']],
            'ip-lists' => ['LIST1', ['ip_list_name' => 'Allowed', 'ip_address' => '10.0.0.5']],
            'queue-groups' => ['QG1', ['queue_group_name' => 'Queue', 'active' => 'Y']],
            'phone-aliases' => ['PA1', ['alias_name' => 'Floor', 'logins_list' => '8001,8002']],
            'group-aliases' => ['GA1', ['group_alias_name' => 'Main', 'caller_id_number' => '5551230000']],
            'campaign-groups' => ['CGRP1', ['campaign_group_name' => 'Sales', 'campaigns' => '1,2', 'transfer_connect' => 'DIRECT']],
        ];
        foreach ($cases as $path => [$code, $settings]) {
            $this->getJson($this->url($path.'/schema'))->assertOk()->assertJsonStructure(['data' => ['sections' => [['fields']]]]);
            $this->postJson($this->url($path), ['code' => $code, 'settings' => $settings])->assertCreated();
            $this->postJson($this->url($path), ['code' => $code, 'settings' => []])->assertStatus(422);
            $this->postJson($this->url($path), ['code' => 'bad code!', 'settings' => []])->assertStatus(422);
            $this->postJson($this->url($path), ['code' => 'ZZ', 'settings' => ['nope' => 'x']])->assertStatus(422);
            $this->getJson($this->url($path))->assertOk()->assertJsonCount(1, 'data');
            $this->getJson($this->url($path.'/'.$code))->assertOk()->assertJsonPath('data.code', $code);
            $this->putJson($this->url($path.'/'.$code), ['expected_revision' => 1, 'settings' => []])->assertOk()->assertJsonPath('data.revision', 2);
            $this->deleteJson($this->url($path.'/'.$code))->assertOk();
        }
        $this->postJson($this->url('voicemail'), ['code' => '5555', 'settings' => ['pass' => 'secretpin']])->assertCreated()->assertJsonPath('data.settings.pass', '')->assertJsonPath('data.secrets_set.0', 'pass');
        $this->postJson($this->url('shifts'), ['code' => 'S2', 'settings' => ['report_option' => 'maybe']])->assertStatus(422);
    }

    public function test_lead_loader_templates_are_saved_by_whoever_manages_leads(): void
    {
        $this->boot();
        $this->postJson('/api/v1/organizations/'.$this->org.'/loader-templates', ['code' => 'PACIFIC', 'settings' => ['template_name' => 'Pacific file', 'layout' => 'custom', 'dupcheck' => 'list',
            'mapping' => "Mobile = phone_number\nSurname = last_name"]])->assertCreated()->assertJsonPath('data.name', 'Pacific file');
        $this->getJson('/api/v1/organizations/'.$this->org.'/loader-templates')->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/v1/organizations/'.$this->org.'/loader-templates/PACIFIC')->assertOk()->assertJsonPath('data.settings.dupcheck', 'list');
        $this->postJson('/api/v1/organizations/'.$this->org.'/loader-templates', ['code' => 'BAD', 'settings' => ['dupcheck' => 'everything']])->assertStatus(422);
        $this->putJson('/api/v1/organizations/'.$this->org.'/loader-templates/PACIFIC', ['expected_revision' => 1, 'settings' => ['dupcheck' => 'none']])->assertOk()->assertJsonPath('data.revision', 2);
        $this->getJson($this->url('phones'))->assertOk()->assertJsonCount(0, 'data');   // not mixed up with the other Admin records
        $this->deleteJson('/api/v1/organizations/'.$this->org.'/loader-templates/PACIFIC')->assertOk();
    }

    public function test_a_status_group_gives_its_statuses_to_the_campaigns_that_use_it(): void
    {
        $this->boot();
        $base = '/api/v1/organizations/'.$this->org;
        $codes = fn (int $campaign): array => DB::table('configuration_records')->where('organization_id', $this->org)->where('kind', 'disposition-codes')->whereNull('deleted_at')
            ->whereRaw("(fields->>'campaign_id')::bigint = ?", [$campaign])->get()->map(fn ($r): string => json_decode($r->fields, true)['code'])->sort()->values()->all();
        $this->postJson($base.'/admin/status-groups', ['code' => 'SG1', 'settings' => ['status_group_notes' => 'Closers', 'statuses' => "CLSD,Closed deal,Y\nHIDE,Hidden,N\nTRY,Try later"]])->assertCreated();
        $campaign = $this->postJson($base.'/campaigns', ['code' => 'GRP', 'name' => 'Grouped', 'kind' => 'outreach', 'options' => ['vicidial' => ['status_group_id' => 'SG1'],
            'vicidial_tables' => ['statuses' => [['status' => 'TRY', 'status_name' => 'Own try', 'selectable' => 'Y']]]]])->assertCreated()->json('data.id');
        $this->assertSame(['CLSD', 'TRY'], $codes($campaign), 'the selectable statuses of the group, and the campaign\'s own');
        $this->assertSame('Own try', DB::table('configuration_records')->where('kind', 'disposition-codes')->where('name', 'Own try')->value('name'), 'the campaign\'s own status wins');

        $this->putJson($base.'/admin/status-groups/SG1', ['expected_revision' => 1, 'settings' => ['statuses' => "NEWONE,Brand new,Y"]])->assertOk();
        $this->assertSame(['NEWONE', 'TRY'], $codes($campaign), 'editing the group updates its campaigns and drops removed statuses');
        $this->deleteJson($base.'/admin/status-groups/SG1')->assertOk();
        $this->assertSame(['TRY'], $codes($campaign), 'deleting the group removes what it gave');
    }

    public function test_cid_groups_pick_the_caller_id_by_area_code_state_or_at_random(): void
    {
        $this->boot();
        $base = '/api/v1/organizations/'.$this->org;
        $pick = fn (string $group, string $to): ?string => \App\Modules\Agents\CidGroup::pick($this->org, $group, $to);
        $this->postJson($base.'/admin/cid-groups', ['code' => 'AREA', 'settings' => ['cid_group_type' => 'AREACODE', 'cids' => "214,12145559999,Dallas,Y\n310,13105558888,LA,Y\n212,12125557777,NY,N"]])->assertCreated();
        $this->assertSame('2145559999', $pick('AREA', '+1 (214) 555-0100'));
        $this->assertSame('3105558888', $pick('AREA', '3105550101'));
        $this->assertNull($pick('AREA', '2125550101'), 'an inactive line is not used');
        $this->assertNull($pick('AREA', '9995550101'), 'no line for the area code keeps the usual caller id');
        $this->assertNull($pick('MISSING', '2145550101'));
        $this->assertNull($pick('---DISABLED---', '2145550101'));

        $list = DB::table('lead_lists')->insertGetId(['organization_id' => $this->org, 'name' => 'L', 'fields' => '[]']);
        DB::table('lead_records')->insert(['organization_id' => $this->org, 'list_id' => $list, 'subject_ref' => 'sub_x1', 'attributes' => json_encode(['phone_number' => '4045550101', 'state' => 'GA']), 'provenance' => 'lab']);
        $this->postJson($base.'/admin/cid-groups', ['code' => 'STATES', 'settings' => ['cid_group_type' => 'STATE', 'cids' => "GA,14045556666,Georgia,Y"]])->assertCreated();
        $this->assertSame('4045556666', $pick('STATES', '4045550101'), 'the lead\'s state decides');
        $this->assertNull($pick('STATES', '2145550101'));
        $this->postJson($base.'/admin/cid-groups', ['code' => 'ANY', 'settings' => ['cid_group_type' => 'NONE', 'cids' => "x,18005551212,Main,Y"]])->assertCreated();
        $this->assertSame('8005551212', $pick('ANY', '2145550101'));
    }
}
