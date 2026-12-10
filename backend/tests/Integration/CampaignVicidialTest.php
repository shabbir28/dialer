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
}
