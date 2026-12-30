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

    public function test_the_numbers_of_a_person_are_changed_released_and_protected(): void
    {
        [$super, $org] = $this->member();
        $this->asMember($super);
        $agent = User::create(['name' => 'Agent Two', 'email' => Str::uuid().'@goconnectivo.com', 'password' => 'Agent-Pass-12345', 'platform_role' => 'agent'])->refresh();
        $other = User::create(['name' => 'Agent Three', 'email' => Str::uuid().'@goconnectivo.com', 'password' => 'Agent-Pass-12345', 'platform_role' => 'agent'])->refresh();
        foreach ([$agent, $other] as $i => $person) {
            DB::table('organization_memberships')->insert(['organization_id' => $org->id, 'user_id' => $person->id, 'role' => 'viewer']);
            DB::table('carrier_assets')->insert(['organization_id' => $org->id, 'code' => 'EQ'.$i, 'kind' => 'endpoint', 'name' => 'Phone '.$i]);
            ConfigurationRecord::forceCreate(['organization_id' => $org->id, 'kind' => 'extension-profiles', 'name' => 'Line 200'.$i, 'version' => 1,
                'fields' => ['assigned_user_id' => $person->id, 'softphone' => 'Yes', 'status' => 'Active', 'number' => '200'.$i, 'asset_code' => 'EQ'.$i, 'caller_id' => $i === 1 ? '+1 (555) 010-0200' : '']]);
        }
        foreach (['5550100100', '5550100101'] as $number) {
            DB::table('inbound_destinations')->insert(['organization_id' => $org->id, 'code' => 'did_1'.$number, 'name' => $number, 'kind' => 'did', 'status' => 'approved']);
        }
        $url = '/api/v1/organizations/'.$org->id.'/user-dids/';

        $this->putJson($url.$agent->id, ['inbound_did' => '(555) 010-0100', 'outbound_did' => '5550100101'])->assertOk()
            ->assertJsonPath('data.inbound.0', '+1 555 010 0100')->assertJsonPath('data.outbound', '+1 555 010 0101');
        // A number somebody else uses is refused; clearing a number releases it for others.
        $this->putJson($url.$other->id, ['outbound_did' => '5550100101'])->assertUnprocessable();
        $this->putJson($url.$agent->id, ['inbound_did' => '5550100100', 'outbound_did' => null])->assertOk()->assertJsonPath('data.outbound', null);
        $this->putJson($url.$other->id, ['outbound_did' => '5550100101'])->assertOk()->assertJsonPath('data.outbound', '+1 555 010 0101');
        // Changing the inbound number releases the old one; a brand new number joins the inventory.
        $this->putJson($url.$agent->id, ['inbound_did' => '5550100177'])->assertOk()->assertJsonPath('data.inbound.0', '+1 555 010 0177');
        $this->assertDatabaseHas('inbound_destinations', ['organization_id' => $org->id, 'code' => 'did_5550100177', 'status' => 'approved']);
        $this->putJson($url.$other->id, ['inbound_did' => '5550100100'])->assertOk();
        $this->putJson($url.$agent->id, ['inbound_did' => 'abc'])->assertUnprocessable();
        $this->assertDatabaseHas('identity_audit_events', ['action' => 'configuration.did-preferences.updated']);

        $nobody = User::create(['name' => 'No Line', 'email' => Str::uuid().'@goconnectivo.com', 'password' => 'Agent-Pass-12345', 'platform_role' => 'agent'])->refresh();
        DB::table('organization_memberships')->insert(['organization_id' => $org->id, 'user_id' => $nobody->id, 'role' => 'viewer']);
        // An agent may not even see, let alone change, another person's numbers.
        // An agent may not change numbers.
        $this->asMember($agent);
        $this->putJson($url.$other->id, ['inbound_did' => '5550100199'])->assertNotFound();
    }
}
