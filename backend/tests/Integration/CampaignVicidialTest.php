<?php

declare(strict_types=1);

namespace Tests\Integration;

final class CampaignVicidialTest extends WorkspaceTestCase
{
    public function test_vicidial_screen_settings_are_saved_validated_and_kept_beside_the_dialer_options(): void
    {
        [$super, $org] = $this->member();
        $this->asMember($super);
        $base = '/api/v1/organizations/'.$org->id.'/campaigns';
        $settings = ['dial_method' => 'ADAPT_TAPERED', 'auto_dial_level' => '2.5', 'lead_order' => 'DOWN LAST NAME', 'campaign_recording' => 'ALLFORCE',
            'use_internal_dnc' => 'AREACODE', 'wrapup_seconds' => '15', 'wrapup_message' => 'Wrap up now', 'dial_statuses' => 'NEW NA -'];
        $id = $this->postJson($base, ['code' => 'VICI', 'name' => 'Vici', 'kind' => 'outreach',
            'options' => ['dial_mode' => 'Ratio', 'dial_level' => 2.5, 'requested_status' => 'Active', 'vicidial' => $settings]])->assertCreated()->json('data.id');

        $row = collect($this->getJson($base.'?per_page=100')->assertOk()->json('data'))->firstWhere('id', $id);
        $this->assertEqualsCanonicalizing($settings, array_intersect_key($row['configuration']['options']['vicidial'], $settings));
        $this->assertSame(2.5, (float) $row['configuration']['options']['dial_level']);

        $revision = $row['configuration']['revision'];
        $options = $row['configuration']['options'];
        $options['vicidial']['wrapup_seconds'] = '30';
        $options['vicidial']['scheduled_callbacks'] = 'Y';
        $this->patchJson($base.'/'.$id, ['expected_revision' => $revision, 'options' => $options])->assertOk();
        $row = collect($this->getJson($base.'?per_page=100')->json('data'))->firstWhere('id', $id);
        $this->assertSame('30', $row['configuration']['options']['vicidial']['wrapup_seconds']);
        $this->assertSame('Y', $row['configuration']['options']['vicidial']['scheduled_callbacks']);

        $revision = $row['configuration']['revision'];
        foreach ([['dial_method' => 'TURBO'], ['not_a_vicidial_setting' => 'x'], ['wrapup_message' => str_repeat('a', 300)], ['active' => 'Maybe']] as $bad) {
            $this->patchJson($base.'/'.$id, ['expected_revision' => $revision, 'options' => ['vicidial' => $bad]])->assertStatus(422);
        }
    }

    public function test_the_sub_screen_tables_are_saved_and_each_row_is_checked(): void
    {
        [$super, $org] = $this->member();
        $this->asMember($super);
        $base = '/api/v1/organizations/'.$org->id.'/campaigns';
        $tables = [
            'statuses' => [['status' => 'SALEX', 'status_name' => 'Sale made', 'selectable' => 'Y', 'sale' => 'Y', 'min_sec' => '0', 'max_sec' => '0']],
            'hotkeys' => [['hotkey' => '1', 'status' => 'SALEX'], ['hotkey' => '2', 'status' => 'NI']],
            'recycle' => [['status' => 'NA', 'attempt_delay' => '1800', 'attempt_maximum' => '3', 'active' => 'Y']],
            'auto_alt' => [['status' => 'B'], ['status' => 'NA']],
            'list_mix' => [['vcl_id' => 'MIX1', 'vcl_name' => 'Evening', 'mix_method' => 'EVEN_MIX', 'status' => 'INACTIVE', 'list_mix_container' => '2001|1|50|NEW']],
            'pause_codes' => [['pause_code' => 'LUNCH', 'pause_code_name' => 'Lunch', 'billable' => 'NO', 'require_mgr_approval' => 'NO']],
            'presets' => [['preset_name' => 'Closer', 'preset_number' => '18005550100', 'preset_dtmf' => '', 'preset_hide_number' => 'N'], ['preset_name' => 'D1', 'preset_number' => '(205) 947-8503', 'preset_dtmf' => '123', 'preset_hide_number' => 'Y']],
            'presets_off' => [['preset_name' => 'Closer']],
            'ac_cid' => [['areacode' => '305', 'outbound_cid' => '3055550100', 'cid_description' => 'Miami', 'active' => 'Y']],
        ];
        $id = $this->postJson($base, ['code' => 'TBL', 'name' => 'Tables', 'kind' => 'outreach', 'options' => ['vicidial_tables' => $tables]])->assertCreated()->json('data.id');
        $row = collect($this->getJson($base.'?per_page=100')->assertOk()->json('data'))->firstWhere('id', $id);
        $saved = $row['configuration']['options']['vicidial_tables'];
        $this->assertSame(['1', '2'], array_column($saved['hotkeys'], 'hotkey'));
        $this->assertSame('LUNCH', $saved['pause_codes'][0]['pause_code']);
        $this->assertSame('305', $saved['ac_cid'][0]['areacode']);
        $this->assertSame('Closer', $saved['presets_off'][0]['preset_name']);

        $revision = $row['configuration']['revision'];
        $bad = [
            ['hotkeys' => [['hotkey' => '1', 'status' => 'A'], ['hotkey' => '1', 'status' => 'B']]],
            ['hotkeys' => [['hotkey' => '10', 'status' => 'A']]],
            ['statuses' => [['status' => 'TOOLONGX', 'status_name' => 'x']]],
            ['statuses' => [['status_name' => 'no code']]],
            ['recycle' => [['status' => 'NA', 'attempt_delay' => '30', 'attempt_maximum' => '3', 'active' => 'Y']]],
            ['presets' => [['preset_name' => 'X', 'preset_number' => 'call me']]],
            ['ac_cid' => [['areacode' => '305', 'outbound_cid' => '3055550100', 'extra' => 'x']]],
            ['unknown_table' => []],
        ];
        foreach ($bad as $tables) {
            $this->patchJson($base.'/'.$id, ['expected_revision' => $revision, 'options' => ['vicidial_tables' => $tables]])->assertStatus(422);
        }
    }
}
