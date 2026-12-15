<?php

declare(strict_types=1);

namespace Tests\Integration;

use Illuminate\Support\Facades\DB;

final class TrunkDeleteTest extends WorkspaceTestCase
{
    private const PROFILE = ['group_id' => 1, 'driver' => 'PJSIP', 'peer' => 'Other SIP peer', 'host' => '203.0.113.50', 'port' => 5060, 'transport' => 'UDP',
        'auth' => 'IP allowlist', 'codec' => 'PCMU', 'dtmf' => 'RFC4733', 'media' => 'RTP', 'three_way' => 'disabled', 'channel_limit' => 1, 'status' => 'ready'];

    public function test_a_sip_trunk_is_deleted_for_good_and_taken_off_the_numbers_that_used_it(): void
    {
        [$user, $org] = $this->member('owner', 'admin');
        $this->asMember($user);
        $base = '/api/v1/organizations/'.$org->id.'/carrier-assets';
        $id = $this->postJson($base, ['code' => 'TRK-DEL1', 'name' => 'Trunk to delete', 'kind' => 'carrier', 'provider_key' => null, 'profile' => self::PROFILE])->assertCreated()->json('data.id');
        $this->assertSame(1, DB::table('configuration_records')->where('kind', 'sip-profiles')->where('fields->asset_code', 'TRK-DEL1')->count());

        $did = $this->postJson('/api/v1/organizations/'.$org->id.'/campaign-dids', ['did' => '+1 555 010 0188', 'scope' => 'inbound', 'carrier_codes' => ['TRK-DEL1']])->assertCreated()->json('data.id');
        $this->deleteJson($base.'/'.$id.'/permanent')->assertOk()->assertJsonPath('data.deleted', true);
        $this->assertSame([], json_decode((string) DB::table('campaign_dids')->where('id', $did)->value('carrier_codes'), true), 'the number keeps working, only without that trunk');
        $this->assertDatabaseMissing('carrier_assets', ['id' => $id]);
        $this->assertSame(0, DB::table('configuration_records')->where('kind', 'sip-profiles')->where('fields->asset_code', 'TRK-DEL1')->count());
        $this->assertSame(0, DB::table('carrier_configuration_versions')->where('registry_id', $id)->count());
        $this->deleteJson($base.'/'.$id.'/permanent')->assertNotFound();

        // An archived trunk can be deleted for good as well.
        $old = $this->postJson($base, ['code' => 'TRK-DEL2', 'name' => 'Old trunk', 'kind' => 'carrier', 'provider_key' => null, 'profile' => [...self::PROFILE, 'host' => '203.0.113.51']])->assertCreated()->json('data.id');
        $this->deleteJson($base.'/'.$old)->assertOk();
        $this->deleteJson($base.'/'.$old.'/permanent')->assertOk();
        $this->assertDatabaseMissing('carrier_assets', ['id' => $old]);
    }

    public function test_only_trunks_in_the_members_organization_can_be_deleted_by_a_manager(): void
    {
        [$user, $org] = $this->member('owner', 'admin');
        [, $other] = $this->member('owner', 'admin');
        $foreign = DB::table('carrier_assets')->insertGetId(['organization_id' => $other->id, 'code' => 'OTHER1', 'kind' => 'carrier', 'name' => 'Not mine']);
        $endpoint = DB::table('carrier_assets')->insertGetId(['organization_id' => $org->id, 'code' => 'EXT1', 'kind' => 'endpoint', 'name' => 'Phone']);
        $this->asMember($user);
        $base = '/api/v1/organizations/'.$org->id.'/carrier-assets';
        $this->deleteJson($base.'/'.$foreign.'/permanent')->assertNotFound();
        $this->deleteJson($base.'/'.$endpoint.'/permanent')->assertStatus(422);
        $this->assertDatabaseHas('carrier_assets', ['id' => $foreign]);
        $this->assertDatabaseHas('carrier_assets', ['id' => $endpoint]);
    }

    public function test_a_campaign_is_deleted_for_good_with_its_groups_numbers_and_assignments(): void
    {
        [$user, $org] = $this->member('owner', 'admin');
        $this->asMember($user);
        $mk = fn (string $code, ?int $parent = null) => DB::table('campaigns')->insertGetId(['organization_id' => $org->id, 'code' => $code, 'name' => $code, 'kind' => 'service', 'provider_key' => null, 'current_version' => 0, 'parent_id' => $parent]);
        $campaign = $mk('SALESX');
        $group = $mk('CLOSERX', $campaign);
        $other = $mk('OTHERX');
        foreach ([$campaign, $group, $other] as $c) {
            DB::table('campaign_assignments')->insert(['organization_id' => $org->id, 'user_id' => $user->id, 'campaign_id' => $c, 'created_at' => now()]);
        }
        DB::table('campaign_dids')->insert(['organization_id' => $org->id, 'did' => '15550100199', 'scope' => 'campaign', 'campaign_id' => $campaign, 'carrier_codes' => '[]', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('admin_records')->insert(['organization_id' => $org->id, 'kind' => 'campaign_group', 'code' => 'G1', 'name' => 'G', 'revision' => 1, 'created_at' => now(), 'updated_at' => now(),
            'settings' => json_encode(['campaigns' => $campaign.','.$other, 'campaign_modes' => $campaign.'=DIRECT,'.$other.'=RINGING'])]);

        $base = '/api/v1/organizations/'.$org->id.'/campaigns';
        $this->deleteJson($base.'/'.$campaign.'/permanent')->assertOk()->assertJsonPath('data.deleted', true);
        $this->assertSame(0, DB::table('campaigns')->whereIn('id', [$campaign, $group])->count(), 'the campaign and its group are gone, not archived');
        $this->assertSame(1, DB::table('campaigns')->where('id', $other)->count());
        $this->assertSame(1, DB::table('campaign_assignments')->where('user_id', $user->id)->count());
        $this->assertSame(0, DB::table('campaign_dids')->where('did', '15550100199')->count());
        $settings = json_decode((string) DB::table('admin_records')->where('code', 'G1')->value('settings'), true);
        $this->assertSame((string) $other, $settings['campaigns']);
        $this->assertSame($other.'=RINGING', $settings['campaign_modes']);
        $this->deleteJson($base.'/'.$campaign.'/permanent')->assertNotFound();
    }
}
