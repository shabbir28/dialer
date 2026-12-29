<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Modules\Identity\User;
use App\Modules\Workspace\ConfigurationRecord;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class UserDidsTest extends WorkspaceTestCase
{
    public function test_each_person_is_listed_with_their_inbound_and_outbound_numbers(): void
    {
        [$super, $org] = $this->member();
        $this->asMember($super);
        $agent = User::create(['name' => 'Agent One', 'email' => Str::uuid().'@goconnectivo.com', 'password' => 'Agent-Pass-12345', 'platform_role' => 'agent'])->refresh();
        DB::table('organization_memberships')->insert(['organization_id' => $org->id, 'user_id' => $agent->id, 'role' => 'viewer']);
        DB::table('carrier_assets')->insert(['organization_id' => $org->id, 'code' => 'EP1', 'kind' => 'endpoint', 'name' => 'Phone']);
        $profile = ConfigurationRecord::forceCreate(['organization_id' => $org->id, 'kind' => 'extension-profiles', 'name' => 'Line 1001', 'version' => 1,
            'fields' => ['assigned_user_id' => $agent->id, 'softphone' => 'Yes', 'status' => 'Active', 'number' => '1001', 'asset_code' => 'EP1', 'caller_id' => '+1 (442) 529-3660']]);
        $did = DB::table('inbound_destinations')->insertGetId(['organization_id' => $org->id, 'code' => 'did_12054600275', 'name' => 'Main', 'kind' => 'did', 'status' => 'approved']);
        ConfigurationRecord::forceCreate(['organization_id' => $org->id, 'kind' => 'did-preferences', 'name' => (string) $did, 'version' => 1,
            'fields' => ['active' => true, 'route_type' => 'extension', 'route_id' => $profile->id]]);

        $rows = collect($this->getJson('/api/v1/organizations/'.$org->id.'/user-dids')->assertOk()->json('data'));
        $mine = $rows->firstWhere('user_id', $agent->id);
        self::assertSame('1001', $mine['extension']);
        self::assertCount(1, $mine['inbound']);
        self::assertStringContainsString('205', $mine['inbound'][0]);
        self::assertStringContainsString('442', (string) $mine['outbound']);

        // An inactive route is not listed.
        $preference = ConfigurationRecord::where('kind', 'did-preferences')->where('name', (string) $did)->first();
        $preference->fields = [...$preference->fields, 'active' => false];
        $preference->save();
        self::assertSame([], collect($this->getJson('/api/v1/organizations/'.$org->id.'/user-dids')->json('data'))->firstWhere('user_id', $agent->id)['inbound']);
    }
}
