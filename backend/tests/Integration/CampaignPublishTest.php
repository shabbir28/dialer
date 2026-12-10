<?php

declare(strict_types=1);

namespace Tests\Integration;

use Illuminate\Support\Facades\DB;

final class CampaignPublishTest extends WorkspaceTestCase
{
    public function test_saving_a_campaign_applies_it_without_an_approval_step(): void
    {
        [$super, $org] = $this->member();
        $this->asMember($super);
        $url = '/api/v1/organizations/'.$org->id.'/campaigns';
        $id = $this->postJson($url, ['code' => 'LIVE', 'name' => 'Live now', 'kind' => 'outreach',
            'options' => ['dial_mode' => 'Manual', 'requested_status' => 'Active']])->assertCreated()->json('data.id');
        $row = fn () => collect($this->getJson($url)->assertOk()->json('data'))->firstWhere('id', $id);
        $this->assertSame('active', $row()['configuration']['published_state']);
        $this->assertSame(1, $row()['current_version']);

        $this->patchJson($url.'/'.$id, ['expected_revision' => 1, 'options' => ['dial_mode' => 'Manual', 'requested_status' => 'Paused']])->assertOk();
        $this->assertSame(2, $row()['current_version']);
        $this->assertSame('paused', $row()['configuration']['published_state']);
        $this->assertSame('published', $row()['configuration']['review_state']);
    }

    public function test_release_publishes_versions_that_were_waiting_for_approval(): void
    {
        [$super, $org] = $this->member();
        $this->asMember($super);
        $url = '/api/v1/organizations/'.$org->id.'/campaigns';
        $id = $this->postJson($url, ['code' => 'OLD', 'name' => 'Waiting', 'kind' => 'outreach',
            'options' => ['dial_mode' => 'Manual', 'requested_status' => 'Active']])->assertCreated()->json('data.id');
        // Put the campaign back into the old "waiting for approval" shape.
        DB::table('campaign_configuration_versions')->where('registry_id', $id)->update(['review_state' => 'draft', 'reviewer_id' => null, 'approved_at' => null, 'published_at' => null]);
        DB::table('campaigns')->where('id', $id)->update(['current_version' => 0]);

        $migration = require base_path('database/migrations/2026_12_10_000100_publish_pending_campaign_versions.php');
        $this->assertGreaterThanOrEqual(1, $migration->backfill());
        $this->assertSame(0, $migration->backfill()); // idempotent

        $this->assertSame(1, (int) DB::table('campaigns')->where('id', $id)->value('current_version'));
        $this->assertSame('published', DB::table('campaign_configuration_versions')->where('registry_id', $id)->value('review_state'));
        $campaign = collect($this->getJson($url)->assertOk()->json('data'))->firstWhere('id', $id);
        $this->assertSame('active', $campaign['configuration']['published_state']);
    }
}
