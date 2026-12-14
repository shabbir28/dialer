<?php

declare(strict_types=1);

namespace Tests\Integration;

use Illuminate\Support\Facades\DB;

final class CallMenusTest extends WorkspaceTestCase
{
    private int $org;

    private function boot(): void
    {
        [$admin, $organization] = $this->member();
        $this->org = $organization->id;
        $this->asMember($admin);
    }

    private function url(string $tail = ''): string
    {
        return '/api/v1/organizations/'.$this->org.'/inbound/call-menus'.$tail;
    }

    private function body(array $more = []): array
    {
        return ['code' => 'MAIN', 'name' => 'Main menu', 'settings' => ['menu_prompt' => 'welcome', 'menu_timeout' => '15'],
            'options' => [['value' => '1', 'description' => 'Sales', 'route' => 'EXTENSION', 'route_value' => '8300'], ['value' => 'TIMEOUT', 'route' => 'HANGUP']], ...$more];
    }

    public function test_call_menus_are_created_read_changed_and_deleted(): void
    {
        $this->boot();
        $made = $this->postJson($this->url(), $this->body())->assertCreated()->assertJsonPath('data.revision', 1)->assertJsonPath('data.option_count', 2);
        $this->assertSame('15', $made->json('data.settings.menu_timeout'));
        $this->assertSame('0', $made->json('data.settings.menu_repeat'), 'unsaved settings keep the screen default');
        $this->postJson($this->url(), $this->body())->assertStatus(422);
        $this->postJson($this->url(), $this->body(['code' => 'bad id']))->assertStatus(422);
        $this->assertCount(1, $this->getJson($this->url())->assertOk()->json('data'));
        $edit = fn (array $more) => array_diff_key($this->body($more), ['code' => 1]);
        $this->putJson($this->url('/MAIN'), $edit(['name' => 'Renamed', 'expected_revision' => 1]))->assertOk()->assertJsonPath('data.revision', 2);
        $this->putJson($this->url('/MAIN'), $edit(['expected_revision' => 1]))->assertStatus(409);
        $this->deleteJson($this->url('/MAIN'))->assertOk();
        $this->getJson($this->url('/MAIN'))->assertNotFound();
        $this->assertSame(21, count($this->getJson($this->url('/catalog'))->assertOk()->json('data.keys')));
    }

    public function test_options_are_validated_and_routes_must_point_at_something_that_exists(): void
    {
        $this->boot();
        $post = fn (array $options, string $code = 'M1') => $this->postJson($this->url(), $this->body(['code' => $code, 'options' => $options]));
        $post([['value' => '1', 'route' => 'EXTENSION']])->assertStatus(422);
        $post([['value' => '1', 'route' => 'CALLMENU', 'route_value' => 'NOPE']])->assertStatus(422);
        $post([['value' => '1', 'route' => 'INGROUP', 'route_value' => 'NOPE']])->assertStatus(422);
        $post([['value' => '1', 'route' => 'HANGUP'], ['value' => '1', 'route' => 'HANGUP']])->assertStatus(422);
        $post([['value' => '12', 'route' => 'HANGUP']])->assertStatus(422);
        $post([['value' => '1', 'route' => 'SHELL', 'route_value' => 'x']])->assertStatus(422);
        $post([['value' => '1', 'route' => 'AGI', 'route_value' => 'a; rm -rf /']])->assertStatus(422);
        $this->postJson($this->url(), $this->body(['settings' => ['menu_timeout' => 'abc']]))->assertStatus(422);
        $post([['value' => '1', 'route' => 'CALLMENU', 'route_value' => 'M2']], 'M2')->assertCreated();
        DB::table('inbound_groups')->insert(['organization_id' => $this->org, 'code' => 'SALES', 'name' => 'Sales', 'settings' => '{}', 'created_at' => now(), 'updated_at' => now()]);
        $post([['value' => '2', 'route' => 'INGROUP', 'route_value' => 'SALES']], 'M3')->assertCreated();
    }

    public function test_a_menu_that_is_still_used_cannot_be_deleted(): void
    {
        $this->boot();
        $this->postJson($this->url(), $this->body(['code' => 'TARGET', 'options' => []]))->assertCreated();
        $this->postJson($this->url(), $this->body(['code' => 'LINKER', 'options' => [['value' => '1', 'route' => 'CALLMENU', 'route_value' => 'TARGET']]]))->assertCreated();
        $this->deleteJson($this->url('/TARGET'))->assertStatus(422);
        $this->deleteJson($this->url('/LINKER'))->assertOk();
        $did = DB::table('inbound_destinations')->insertGetId(['organization_id' => $this->org, 'name' => 'Line', 'code' => 'did_15551230000', 'kind' => 'did']);
        DB::table('configuration_records')->insert(['organization_id' => $this->org, 'kind' => 'did-vicidial', 'name' => (string) $did, 'fields' => json_encode(['did_route' => 'CALLMENU', 'menu_id' => 'TARGET']),
            'version' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $this->deleteJson($this->url('/TARGET'))->assertStatus(422);
        DB::table('configuration_records')->where('kind', 'did-vicidial')->delete();
        $this->deleteJson($this->url('/TARGET'))->assertOk();
    }
}
