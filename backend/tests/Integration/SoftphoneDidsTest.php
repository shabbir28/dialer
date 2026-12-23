<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Modules\Agents\ExtensionRouting;
use App\Modules\Identity\User;
use App\Modules\Organizations\Organization;
use App\Modules\Workspace\ConfigurationRecord;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

final class SoftphoneDidsTest extends TestCase
{
    use DatabaseTransactions;

    private Organization $org;
    private User $admin;
    private User $manager;
    /** @var array<string, int> extension number => profile id */
    private array $lines = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->org = Organization::create(['name' => (string) Str::uuid()]);
        $this->admin = $this->person('admin', 'owner');
        $this->manager = $this->person('agent', 'viewer');
        $this->extension('1001', $this->admin->id, '+1 (442) 529-3660');
        $this->extension('1002', $this->manager->id);
        $this->number('did_12054600275', 'Main line', ['route_type' => 'extension', 'route_id' => $this->lines['1002'], 'description' => 'Sales line']);
        $this->number('did_12054600276', 'Support line', ['route_type' => 'queue', 'route_id' => 1]);
        $this->number('did_12054600277', 'Draft line', [], 'draft');
    }

    private function person(string $platformRole, string $role): User
    {
        $user = User::create(['name' => 'Synthetic '.$role, 'email' => Str::uuid().'@example.test', 'password' => Str::random(40), 'platform_role' => $platformRole])->refresh();
        $this->org->members()->attach($user, ['role' => $role]);

        return $user;
    }

    private function as(User $user): void
    {
        $this->app['auth']->forgetGuards();
        $this->actingAs($user, 'web')->withSession(['identity.version' => $user->session_version, 'identity.expires_at' => now()->addHour()->timestamp]);
    }

    private function extension(string $number, int $user, string $callerId = ''): void
    {
        DB::table('carrier_assets')->insert(['organization_id' => $this->org->id, 'code' => 'EP'.$number, 'kind' => 'endpoint', 'name' => 'Line '.$number]);
        $record = ConfigurationRecord::forceCreate(['organization_id' => $this->org->id, 'kind' => 'extension-profiles', 'name' => 'Line '.$number, 'version' => 1,
            'fields' => array_filter(['assigned_user_id' => $user, 'softphone' => 'Yes', 'status' => 'Active', 'number' => $number, 'asset_code' => 'EP'.$number, 'caller_id' => $callerId])]);
        $this->lines[$number] = $record->id;
    }

    private function number(string $code, string $name, array $settings, string $status = 'approved'): int
    {
        $id = DB::table('inbound_destinations')->insertGetId(['organization_id' => $this->org->id, 'code' => $code, 'name' => $name, 'kind' => 'did', 'status' => $status]);
        ConfigurationRecord::forceCreate(['organization_id' => $this->org->id, 'kind' => 'did-preferences', 'name' => (string) $id, 'version' => 1, 'fields' => $settings]);

        return $id;
    }

    private function url(string $path): string
    {
        return '/api/v1/organizations/'.$this->org->id.'/softphone/'.$path;
    }

    public function test_an_agent_sees_the_numbers_assigned_to_their_extension_and_a_super_admin_sees_every_inbound_number(): void
    {
        $this->as($this->manager);
        $agent = $this->getJson($this->url('extension'))->assertOk();
        self::assertSame([['number' => '2054600275', 'display' => '+1 205 460 0275', 'label' => 'Sales line', 'kind' => 'inbound', 'routes_to' => 'Extension 1002']], $agent->json('data.dids'));
        $agent->assertJsonPath('data.caller_id', '2054600275');

        $this->as($this->admin);
        $all = $this->getJson($this->url('extension'))->assertOk();
        self::assertSame(['2054600275', '2054600276', '4425293660'], array_column($all->json('data.dids'), 'number'));
        // The draft number is not offered. The extension's own caller ID is the default until another number is picked.
        $all->assertJsonPath('data.caller_id', '4425293660');
        self::assertSame(['inbound', 'inbound', 'extension'], array_column($all->json('data.dids'), 'kind'));
        self::assertSame(['Extension 1002', 'Queue', 'Extension 1001'], array_column($all->json('data.dids'), 'routes_to'));
    }

    public function test_the_super_admin_picks_the_outbound_number_and_only_from_the_numbers_shown(): void
    {
        $this->as($this->admin);
        $this->putJson($this->url('caller-id'), ['number' => '+1 205 460 0276'])->assertOk()->assertJsonPath('data.caller_id', '2054600276');
        $this->getJson($this->url('extension'))->assertOk()->assertJsonPath('data.caller_id', '2054600276');
        $this->putJson($this->url('caller-id'), ['number' => '2054600277'])->assertUnprocessable();
        $this->putJson($this->url('caller-id'), ['number' => '9995550100'])->assertUnprocessable();
        $this->putJson($this->url('caller-id'), ['number' => 'abc'])->assertUnprocessable();
        $this->getJson($this->url('extension'))->assertOk()->assertJsonPath('data.caller_id', '2054600276');

        // An agent cannot borrow a number that is not assigned to them.
        $this->as($this->manager);
        $this->putJson($this->url('caller-id'), ['number' => '2054600276'])->assertUnprocessable();
        $this->putJson($this->url('caller-id'), ['number' => '2054600275'])->assertOk();
    }

    public function test_the_super_admin_changes_the_inbound_and_outbound_number_of_the_extension_and_an_agent_cannot(): void
    {
        $this->as($this->admin);
        // Extension 1001 (the super admin's line) takes the Support number: it rings 1001 and the queue route it had is replaced.
        $this->putJson($this->url('numbers'), ['inbound' => '+1 205 460 0276', 'outbound' => '+1 205 460 0275'])->assertOk();
        $support = ConfigurationRecord::where('organization_id', $this->org->id)->where('kind', 'did-preferences')
            ->where('name', (string) DB::table('inbound_destinations')->where('organization_id', $this->org->id)->where('code', 'did_12054600276')->value('id'))->first();
        $this->assertSame('extension', $support->fields['route_type']);
        $this->assertSame($this->lines['1001'], $support->fields['route_id']);
        $this->assertSame('2054600275', ConfigurationRecord::find($this->lines['1001'])->fields['caller_id']);
        $this->assertSame(2, ConfigurationRecord::find($this->lines['1001'])->version);
        $shown = collect($this->getJson($this->url('extension'))->assertOk()->json('data.dids'))->firstWhere('number', '2054600276');
        $this->assertSame('Extension 1001', $shown['routes_to']);

        // Choosing another inbound number releases the first one from this extension.
        $this->putJson($this->url('numbers'), ['inbound' => '2054600275'])->assertOk();
        $this->assertArrayNotHasKey('route_type', ConfigurationRecord::find($support->id)->fields);
        // A number that is not in the inventory or is still a draft is refused.
        $this->putJson($this->url('numbers'), ['inbound' => '2054609999'])->assertUnprocessable();
        $this->putJson($this->url('numbers'), ['outbound' => '2054600277'])->assertUnprocessable();

        $this->as($this->manager);
        $this->putJson($this->url('numbers'), ['inbound' => '2054600276'])->assertForbidden();
    }

    public function test_a_number_can_be_removed_from_the_inventory_unless_it_is_still_in_use(): void
    {
        $base = '/api/v1/organizations/'.$this->org->id.'/inbound/destinations/';
        $id = fn (string $code): int => (int) DB::table('inbound_destinations')->where('organization_id', $this->org->id)->where('code', $code)->value('id');
        $this->as($this->admin);

        // Used as the outbound number of extension 1001 and added to a campaign: refused with the reason.
        $caller = $this->number('did_14425293660', 'Caller ID', []);
        $this->deleteJson($base.$caller)->assertUnprocessable()->assertJsonFragment(['number' => ['This number cannot be removed yet: it is the outbound number of extension 1001.']]);
        // The person can choose to clear the number from the extension and remove it in one step; the extension stays.
        $this->deleteJson($base.$caller, ['release' => true])->assertOk();
        $this->assertFalse(DB::table('inbound_destinations')->where('id', $caller)->exists());
        $line = ConfigurationRecord::where('organization_id', $this->org->id)->where('kind', 'extension-profiles')->where('fields->number', '1001')->first();
        $this->assertNotNull($line);
        $this->assertArrayNotHasKey('caller_id', $line->fields);
        $campaign = DB::table('campaigns')->insertGetId(['organization_id' => $this->org->id, 'code' => 'RM'.Str::upper(Str::random(5)), 'name' => 'Removal', 'kind' => 'outreach', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('campaign_dids')->insert(['organization_id' => $this->org->id, 'campaign_id' => $campaign, 'did' => '2054600276', 'scope' => 'campaign', 'carrier_codes' => '[]', 'created_at' => now(), 'updated_at' => now()]);
        $this->deleteJson($base.$id('did_12054600276'))->assertUnprocessable();

        // A free number goes, with its settings; a missing one is 404; an agent cannot remove numbers.
        $draft = $id('did_12054600277');
        $this->as($this->manager);
        $this->deleteJson($base.$draft)->assertForbidden();
        $this->as($this->admin);
        $this->deleteJson($base.$draft)->assertOk()->assertJsonPath('data.id', $draft);
        $this->assertFalse(DB::table('inbound_destinations')->where('id', $draft)->exists());
        $this->assertFalse(ConfigurationRecord::where('kind', 'did-preferences')->where('name', (string) $draft)->exists());
        $this->deleteJson($base.$draft)->assertNotFound();
        $this->assertTrue(DB::table('inbound_destinations')->where('id', $id('did_12054600275'))->exists());
    }

    public function test_the_number_of_an_inventory_entry_can_be_changed_and_follows_into_the_places_that_use_it_unless_it_is_taken(): void
    {
        $base = '/api/v1/organizations/'.$this->org->id.'/inbound/destinations/';
        $id = fn (string $code): int => (int) DB::table('inbound_destinations')->where('organization_id', $this->org->id)->where('code', $code)->value('id');
        $this->as($this->admin);
        $draft = $id('did_12054600277');
        $save = fn (int $destination, string $code, string $name = 'Renumbered') => $this->putJson($base.$destination.'/settings', ['expected_version' => 1, 'settings' => (object) [], 'name' => $name, 'code' => $code]);

        $save($draft, 'did_12054600299')->assertOk();
        $this->assertSame('did_12054600299', DB::table('inbound_destinations')->where('id', $draft)->value('code'));
        $this->assertSame('Renumbered', DB::table('inbound_destinations')->where('id', $draft)->value('name'));
        // Another entry already has that number, and the code must look like a number.
        $other = $this->number('did_12054600288', 'Other', []);
        $save($other, 'did_12054600299')->assertUnprocessable();
        $save($other, 'did_abc')->assertUnprocessable();
        $this->assertSame('did_12054600288', DB::table('inbound_destinations')->where('id', $other)->value('code'));
        // The outbound number of extension 1001 and a campaign number follow the new number.
        $caller = $this->number('did_14425293660', 'Caller ID', []);
        $campaign = DB::table('campaigns')->insertGetId(['organization_id' => $this->org->id, 'code' => 'RN'.Str::upper(Str::random(5)), 'name' => 'Renumber', 'kind' => 'outreach', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('campaign_dids')->insert(['organization_id' => $this->org->id, 'campaign_id' => $campaign, 'did' => '4425293660', 'scope' => 'campaign', 'carrier_codes' => '[]', 'created_at' => now(), 'updated_at' => now()]);
        $save($caller, 'did_14425293999')->assertOk();
        $this->assertSame('did_14425293999', DB::table('inbound_destinations')->where('id', $caller)->value('code'));
        $this->assertSame('14425293999', DB::table('campaign_dids')->where('campaign_id', $campaign)->value('did'));
        $this->assertSame('4425293999', ConfigurationRecord::where('organization_id', $this->org->id)->where('kind', 'extension-profiles')->get()->first(fn ($l) => ($l->fields['number'] ?? '') === '1001')->fields['caller_id']);
        // Saving the same number again with a new name is just a rename.
        $save($other, 'did_12054600288', 'Just a name')->assertOk();
        $this->assertSame('Just a name', DB::table('inbound_destinations')->where('id', $other)->value('name'));
    }

    public function test_the_numbers_are_scoped_to_the_workspace(): void
    {
        $other = Organization::create(['name' => (string) Str::uuid()]);
        $outsider = User::create(['name' => 'Outsider', 'email' => Str::uuid().'@example.test', 'password' => Str::random(40), 'platform_role' => 'agent'])->refresh();
        $other->members()->attach($outsider, ['role' => 'viewer']);
        $this->as($outsider);
        $this->getJson($this->url('extension'))->assertNotFound();
        $this->putJson($this->url('caller-id'), ['number' => '2054600275'])->assertNotFound();
    }

    public function test_a_number_assigned_to_an_extension_rings_that_extension(): void
    {
        $routes = tempnam(sys_get_temp_dir(), 'r');
        config(['dialer.softphone.did_routes_file' => $routes, 'dialer.voice.agi' => '127.0.0.1:4574', 'dialer.recordings.directory' => '/var/spool/asterisk/monitor']);
        $this->app->make(ExtensionRouting::class)->sync();
        $dialplan = (string) file_get_contents($routes);
        self::assertStringContainsString('exten => 2054600275,1,NoOp(', $dialplan);
        self::assertStringContainsString('Playback(vm-nobodyavail&vm-goodbye)', $dialplan, 'an agent with no campaign gets the not-available message, never another campaign');
        self::assertDoesNotMatchRegularExpression('/Queue\(org\d+in,,,,60\)/', $dialplan);
        self::assertStringContainsString('MixMonitor(', $dialplan);
        self::assertStringContainsString('exten => +12054600275,1,Goto(2054600275,1)', $dialplan);
        // A queue route and a draft number are not routed here, and the extension's caller ID still rings its own extension.
        self::assertStringNotContainsString('2054600276,1', $dialplan);
        self::assertStringNotContainsString('2054600277,1', $dialplan);
        self::assertStringContainsString('exten => 4425293660,1', $dialplan);
        unlink($routes);
    }

    public function test_assigning_from_the_numbers_page_is_picked_up_without_touching_the_call_server_by_hand(): void
    {
        $routes = tempnam(sys_get_temp_dir(), 'r');
        config(['dialer.softphone.did_routes_file' => $routes, 'dialer.voice.agi' => '']);
        $this->as($this->admin);
        $base = '/api/v1/organizations/'.$this->org->id.'/inbound/destinations';
        $id = DB::table('inbound_destinations')->where('code', 'did_12054600276')->value('id');
        $options = $this->getJson('/api/v1/organizations/'.$this->org->id.'/inbound/number-routing-options')->assertOk();
        self::assertContains('1001', array_column($options->json('data.extension'), 'number'));
        $this->putJson($base.'/'.$id.'/settings', ['expected_version' => 1, 'settings' => ['active' => true, 'route_type' => 'extension', 'route_id' => $this->lines['1001']]])->assertOk();
        self::assertStringContainsString("exten => 2054600276,1,NoOp(", (string) file_get_contents($routes));
        self::assertStringContainsString('Playback(vm-nobodyavail', (string) file_get_contents($routes));
        unlink($routes);
    }
}
