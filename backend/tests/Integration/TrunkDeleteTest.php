<?php

declare(strict_types=1);

namespace Tests\Integration;

use Illuminate\Support\Facades\DB;

final class TrunkDeleteTest extends WorkspaceTestCase
{
    private const PROFILE = ['group_id' => 1, 'driver' => 'PJSIP', 'peer' => 'Other SIP peer', 'host' => '203.0.113.50', 'port' => 5060, 'transport' => 'UDP',
        'auth' => 'IP allowlist', 'codec' => 'PCMU', 'dtmf' => 'RFC4733', 'media' => 'RTP', 'three_way' => 'disabled', 'channel_limit' => 1, 'status' => 'ready'];

    public function test_a_sip_trunk_is_deleted_for_good_unless_a_number_still_uses_it(): void
    {
        [$user, $org] = $this->member('owner', 'admin');
        $this->asMember($user);
        $base = '/api/v1/organizations/'.$org->id.'/carrier-assets';
        $id = $this->postJson($base, ['code' => 'TRK-DEL1', 'name' => 'Trunk to delete', 'kind' => 'carrier', 'provider_key' => null, 'profile' => self::PROFILE])->assertCreated()->json('data.id');
        $this->assertSame(1, DB::table('configuration_records')->where('kind', 'sip-profiles')->where('fields->asset_code', 'TRK-DEL1')->count());

        $did = $this->postJson('/api/v1/organizations/'.$org->id.'/campaign-dids', ['did' => '+1 555 010 0188', 'scope' => 'inbound', 'carrier_codes' => ['TRK-DEL1']])->assertCreated()->json('data.id');
        $this->deleteJson($base.'/'.$id.'/permanent')->assertStatus(422)->assertJsonPath('error.details.trunk.0', 'This trunk is still allowed on 1 number(s). Remove it from those numbers first.');
        $this->assertDatabaseHas('carrier_assets', ['id' => $id]);

        $this->patchJson('/api/v1/organizations/'.$org->id.'/campaign-dids/'.$did, ['carrier_codes' => []])->assertOk();
        $this->deleteJson($base.'/'.$id.'/permanent')->assertOk()->assertJsonPath('data.deleted', true);
        $this->assertDatabaseMissing('carrier_assets', ['id' => $id]);
        $this->assertSame(0, DB::table('configuration_records')->where('kind', 'sip-profiles')->where('fields->asset_code', 'TRK-DEL1')->count());
        $this->assertSame(0, DB::table('carrier_configuration_versions')->where('registry_id', $id)->count());
        $this->deleteJson($base.'/'.$id.'/permanent')->assertNotFound();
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
}
