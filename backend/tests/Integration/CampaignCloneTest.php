<?php

declare(strict_types=1);

namespace Tests\Integration;

use Illuminate\Support\Facades\DB;

final class CampaignCloneTest extends WorkspaceTestCase
{
    public function test_clone_copies_published_settings_as_paused_and_nothing_else(): void
    {
        [$admin, $org] = $this->member('owner', 'admin');
        [$agent] = $this->member('owner', 'agent');
        $this->asMember($admin);
        $base = '/api/v1/organizations/'.$org->id.'/campaigns';
        $source = $this->postJson($base, ['code' => 'SRC', 'name' => 'Source', 'kind' => 'outreach',
            'options' => ['requested_status' => 'Active', 'permit_transfer' => 'Deny']])->assertCreated()->json('data.id');
        DB::table('campaign_assignments')->insert(['organization_id' => $org->id, 'user_id' => $agent->id, 'campaign_id' => $source, 'created_at' => now()]);

        $copy = $this->postJson($base.'/'.$source.'/clone', ['code' => 'SRC-COPY', 'name' => 'Source copy'])->assertCreated()
            ->assertJsonPath('data.code', 'SRC-COPY')->json('data.id');
        $options = json_decode((string) DB::table('campaign_configuration_versions as v')->join('campaign_version_options as o', 'o.version_id', '=', 'v.id')
            ->where('v.registry_id', $copy)->value('o.options'), true);
        self::assertSame('Deny', $options['permit_transfer']);
        self::assertSame('Paused', $options['requested_status']);
        self::assertSame(1, DB::table('campaigns')->where('id', $copy)->value('current_version'));
        self::assertSame(0, DB::table('campaign_assignments')->where('campaign_id', $copy)->where('user_id', $agent->id)->count());
        $this->postJson($base.'/'.$source.'/clone', ['code' => 'SRC-COPY', 'name' => 'Again'])->assertStatus(409);
        $this->postJson($base.'/'.$source.'/clone', ['code' => 'bad code', 'name' => 'x'])->assertUnprocessable();
        $this->postJson($base.'/999999/clone', ['code' => 'NOPE', 'name' => 'x'])->assertNotFound();
        self::assertSame(1, DB::table('identity_audit_events')->where('action', 'campaigns.cloned')->count());
    }
}
