<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Modules\Inbound\DidVicidial;
use Illuminate\Support\Facades\DB;

final class DidVicidialTest extends WorkspaceTestCase
{
    private int $org;
    private int $did;

    private function boot(): void
    {
        [$admin, $organization] = $this->member();
        $this->org = $organization->id;
        $this->asMember($admin);
        $this->did = DB::table('inbound_destinations')->insertGetId(['organization_id' => $this->org, 'name' => 'Main line', 'code' => 'did_15551234567', 'kind' => 'did']);
    }

    private function url(string $tail = ''): string
    {
        return '/api/v1/organizations/'.$this->org.'/inbound/dids'.$tail;
    }

    public function test_the_did_list_and_modify_screen_show_the_defaults_then_the_saved_settings(): void
    {
        $this->boot();
        $row = $this->getJson($this->url())->assertOk()->json('data.0');
        $this->assertSame('+15551234567', $row['number']);
        $this->assertSame('Y', $row['active']);
        $view = $this->getJson($this->url('/'.$this->did))->assertOk();
        $this->assertSame(0, $view->json('data.version'));
        $this->putJson($this->url('/'.$this->did), ['expected_version' => 0, 'settings' => ['did_description' => 'Sales DID', 'did_route' => 'EXTEN', 'extension' => '8300', 'record_call' => 'Y']])
            ->assertOk()->assertJsonPath('data.version', 1)->assertJsonPath('data.settings.did_description', 'Sales DID');
        $this->assertSame('EXTEN', $this->getJson($this->url())->json('data.0.route'));
        $this->assertSame('Sales DID', $this->getJson($this->url())->json('data.0.description'));
        $this->putJson($this->url('/'.$this->did), ['expected_version' => 0, 'settings' => ['did_description' => 'Stale']])->assertStatus(409);
        $this->assertGreaterThan(50, count(DidVicidial::catalog()));
        $this->assertCount(6, $this->getJson($this->url('/catalog'))->assertOk()->json('data.sections'));
    }

    public function test_every_default_of_the_screen_is_a_valid_value(): void
    {
        $this->boot();
        $defaults = array_map(fn (array $f): string => $f['default'], DidVicidial::catalog());
        $this->putJson($this->url('/'.$this->did), ['expected_version' => 0, 'settings' => [...$defaults, 'did_route' => 'EXTEN', 'extension' => '1']])->assertOk();
    }

    public function test_a_route_must_name_its_target_and_an_in_group_must_exist(): void
    {
        $this->boot();
        $put = fn (array $settings, int $v = 0) => $this->putJson($this->url('/'.$this->did), ['expected_version' => $v, 'settings' => $settings]);
        $put(['did_route' => 'EXTEN'])->assertStatus(422);
        $put(['did_route' => 'IN_GROUP', 'group_id' => 'NOPE'])->assertStatus(422);
        $put(['did_route' => 'AGENT'])->assertStatus(422);
        $put(['did_route' => 'EXTEN', 'extension' => '8300', 'filter_inbound_number' => 'GROUP', 'filter_action' => 'PHONE'])->assertStatus(422);
        $put(['did_route' => 'EXTEN', 'extension' => '8300', 'filter_inbound_number' => 'URL', 'filter_action' => 'EXTEN', 'filter_extension' => '1', 'filter_url' => 'javascript:x'])->assertStatus(422);
        $put(['did_route' => 'CALLMENU', 'menu_id' => 'NOMENU'])->assertStatus(422);
        DB::table('call_menus')->insert(['organization_id' => $this->org, 'code' => 'MAIN', 'name' => 'Main', 'settings' => '{}', 'options' => '[]', 'created_at' => now(), 'updated_at' => now()]);
        $put(['did_route' => 'EXTEN', 'bogus' => 'x'])->assertStatus(422);
        $put(['did_route' => 'sideways'])->assertStatus(422);
        DB::table('inbound_groups')->insert(['organization_id' => $this->org, 'code' => 'SALES', 'name' => 'Sales', 'settings' => '{}', 'created_at' => now(), 'updated_at' => now()]);
        $put(['did_route' => 'CALLMENU', 'menu_id' => 'MAIN'])->assertOk();
        $put(['did_route' => 'IN_GROUP', 'group_id' => 'SALES'], 1)->assertOk()->assertJsonPath('data.settings.group_id', 'SALES');
    }

    public function test_a_number_of_another_admin_group_is_hidden_from_an_admin_of_this_group(): void
    {
        $this->boot();
        $branch = DB::table('organization_branches')->insertGetId(['organization_id' => $this->org, 'name' => 'Main']);
        $mine = DB::table('organization_teams')->insertGetId(['organization_id' => $this->org, 'branch_id' => $branch, 'name' => 'Mine']);
        $other = DB::table('organization_teams')->insertGetId(['organization_id' => $this->org, 'branch_id' => $branch, 'name' => 'Other']);
        $second = DB::table('inbound_destinations')->insertGetId(['organization_id' => $this->org, 'name' => 'Second', 'code' => 'did_15559876543', 'kind' => 'did']);
        $third = DB::table('inbound_destinations')->insertGetId(['organization_id' => $this->org, 'name' => 'Third', 'code' => 'did_15550001111', 'kind' => 'did']);
        $set = fn (int $id, int $team) => $this->putJson($this->url('/'.$id), ['expected_version' => 0, 'user_group_id' => $team, 'settings' => ['did_route' => 'EXTEN', 'extension' => '1']])->assertOk();
        $set($second, $mine);
        $set($third, $other);
        $this->putJson($this->url('/'.$this->did), ['expected_version' => 0, 'user_group_id' => 999999])->assertStatus(422);
        $this->assertCount(3, $this->getJson($this->url())->json('data'), 'a Super Admin sees every number');

        $user = \App\Modules\Identity\User::create(['email' => \Illuminate\Support\Str::uuid().'@example.test', 'name' => 'Group admin', 'password' => \Illuminate\Support\Str::random(36), 'platform_role' => 'operator'])->refresh();
        DB::table('organization_memberships')->insert(['organization_id' => $this->org, 'user_id' => $user->id, 'role' => 'owner', 'team_id' => $mine]);
        $this->asMember($user);
        $ids = array_column($this->getJson($this->url())->assertOk()->json('data'), 'id');
        sort($ids);
        $this->assertSame([$this->did, $second], $ids, 'a number with no group and the number of its own group');
        $this->getJson($this->url('/'.$third))->assertNotFound();
    }
}
