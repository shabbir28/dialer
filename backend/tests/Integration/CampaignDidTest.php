<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Modules\Agents\ExtensionRouting;
use App\Modules\Identity\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class CampaignDidTest extends WorkspaceTestCase
{
    private int $org;
    /** @var array<string, int> */
    private array $campaign = [];

    private function agent(string $role, string $extension, ?int $campaign): int
    {
        $id = $this->postJson('/api/v1/identity/users', ['name' => 'User '.$extension, 'email' => 'did.'.Str::lower(Str::random(6)).'@goconnectivo.com', 'password' => 'Agent-12345678',
            'role' => $role, 'organization_id' => $this->org])->assertCreated()->json('data.id');
        if ($campaign !== null) {
            $this->putJson('/api/v1/organizations/'.$this->org.'/campaign-assignments/'.$id, ['campaign_ids' => [$campaign]])->assertOk();
        }
        DB::table('carrier_assets')->insert(['organization_id' => $this->org, 'code' => 'EP'.$extension, 'kind' => 'endpoint', 'name' => 'Line '.$extension]);
        DB::table('configuration_records')->insert(['organization_id' => $this->org, 'kind' => 'extension-profiles', 'name' => 'Line '.$extension, 'version' => 1, 'created_at' => now(), 'updated_at' => now(),
            'fields' => json_encode(['assigned_user_id' => $id, 'softphone' => 'Yes', 'status' => 'Active', 'number' => $extension, 'asset_code' => 'EP'.$extension])]);

        return $id;
    }

    public function test_a_campaign_number_rings_only_its_agents_and_an_inbound_number_rings_every_campaign_longest_free_first(): void
    {
        [$super, $organization] = $this->member();
        $this->org = $organization->id;
        $this->asMember($super);
        $base = '/api/v1/organizations/'.$this->org;
        foreach (['alpha', 'beta'] as $name) {
            $this->campaign[$name] = $this->postJson($base.'/campaigns', ['code' => 'D'.Str::upper(Str::random(5)), 'name' => $name, 'kind' => 'outreach'])->assertCreated()->json('data.id');
        }
        $this->agent('agent', '2001', $this->campaign['alpha']);
        $this->agent('agent', '2002', $this->campaign['beta']);
        $this->agent('team_lead', '2003', $this->campaign['alpha']);
        $queues = tempnam(sys_get_temp_dir(), 'q');
        $routes = tempnam(sys_get_temp_dir(), 'r');
        config(['dialer.softphone.secret' => 'synthetic-secret', 'dialer.softphone.endpoints_file' => tempnam(sys_get_temp_dir(), 'e'), 'dialer.softphone.did_routes_file' => $routes,
            'dialer.softphone.queues_file' => $queues, 'dialer.recordings.directory' => '/rec']);

        $this->postJson($base.'/campaign-dids', ['did' => '+1 (555) 010-0111', 'scope' => 'campaign', 'campaign_id' => $this->campaign['alpha']])->assertCreated()
            ->assertJsonPath('data.did', '5550100111')->assertJsonPath('data.campaign_name', 'alpha');
        $inbound = $this->postJson($base.'/campaign-dids', ['did' => '5550100222', 'scope' => 'inbound'])->assertCreated()->json('data.id');
        $this->postJson($base.'/campaign-dids', ['did' => '5550100222', 'scope' => 'inbound'])->assertUnprocessable();
        $this->postJson($base.'/campaign-dids', ['did' => '5550100333', 'scope' => 'campaign'])->assertUnprocessable();
        $this->postJson($base.'/campaign-dids', ['did' => '5550100333', 'scope' => 'inbound', 'campaign_id' => $this->campaign['alpha']])->assertUnprocessable();
        $this->getJson($base.'/campaign-dids')->assertOk()->assertJsonCount(2, 'data');

        $plan = (string) file_get_contents($routes);
        $queue = 'org'.$this->org.'c'.$this->campaign['alpha'];
        self::assertStringContainsString('exten => 5550100111,1', $plan);
        self::assertStringContainsString('Queue('.$queue.',,,,60)', $plan);
        self::assertStringContainsString('Queue(org'.$this->org.'in,,,,60)', $plan);
        $members = (string) file_get_contents($queues);
        [, $campaignPart] = explode('['.$queue.']', $members);
        $campaignPart = strstr($campaignPart, "\n[", true) ?: $campaignPart;   // this queue's own section only
        self::assertStringContainsString('strategy=leastrecent', $campaignPart);
        self::assertStringNotContainsString('member =>', $campaignPart);    // calls wait; agents take them from the Queue list

        $this->deleteJson($base.'/campaign-dids/'.$inbound)->assertOk();
        self::assertStringNotContainsString('exten => 5550100222,1', (string) file_get_contents($routes));
        array_map('unlink', [$queues, $routes]);
    }

    public function test_a_number_keeps_the_name_it_was_given_and_the_dids_list_uses_it_as_description(): void
    {
        [$super, $organization] = $this->member();
        $this->org = $organization->id;
        $this->asMember($super);
        $base = '/api/v1/organizations/'.$this->org;
        $id = $this->postJson($base.'/campaign-dids', ['did' => '5550100601', 'name' => '  Medicare main line ', 'scope' => 'inbound'])->assertCreated()
            ->assertJsonPath('data.name', 'Medicare main line')->json('data.id');
        $this->postJson($base.'/campaign-dids', ['did' => '5550100602', 'scope' => 'inbound'])->assertCreated()->assertJsonPath('data.name', null);
        $this->postJson($base.'/campaign-dids', ['did' => '5550100603', 'name' => str_repeat('x', 81), 'scope' => 'inbound'])->assertUnprocessable();
        $this->getJson($base.'/campaign-dids')->assertOk()->assertJsonPath('data.0.name', 'Medicare main line')->assertJsonPath('data.1.name', null);
        $this->patchJson($base.'/campaign-dids/'.$id, ['name' => 'Renamed line'])->assertOk()->assertJsonPath('data.name', 'Renamed line');
        $this->patchJson($base.'/campaign-dids/'.$id, ['carrier_codes' => []])->assertOk()->assertJsonPath('data.name', 'Renamed line');
        $this->patchJson($base.'/campaign-dids/'.$id, ['name' => ''])->assertOk()->assertJsonPath('data.name', null);
        $this->patchJson($base.'/campaign-dids/'.$id, ['name' => 'Back again'])->assertOk();

        $destination = DB::table('inbound_destinations')->insertGetId(['organization_id' => $this->org, 'kind' => 'did', 'code' => 'did_5550100601', 'name' => '+15550100601', 'status' => 'approved']);
        $row = collect($this->getJson($base.'/inbound/dids?per_page=100')->assertOk()->json('data'))->firstWhere('id', $destination);
        $this->assertSame('Back again', $row['description']);
    }

    public function test_numbers_added_before_names_existed_get_their_description_or_campaign_name(): void
    {
        [$super, $organization] = $this->member();
        $this->org = $organization->id;
        $this->asMember($super);
        $base = '/api/v1/organizations/'.$this->org;
        $campaign = $this->postJson($base.'/campaigns', ['code' => 'N'.Str::upper(Str::random(5)), 'name' => 'Jr Closer', 'kind' => 'outreach'])->assertCreated()->json('data.id');
        $make = fn (string $did, string $scope, ?string $name) => DB::table('campaign_dids')->insertGetId(['organization_id' => $this->org, 'campaign_id' => $scope === 'campaign' ? $campaign : null,
            'did' => $did, 'scope' => $scope, 'name' => $name, 'carrier_codes' => '[]', 'created_at' => now(), 'updated_at' => now()]);
        $described = $make('5550100701', 'campaign', null);
        $first = $make('5550100702', 'campaign', null);
        $second = $make('5550100703', 'campaign', null);
        $inbound = $make('5550100704', 'inbound', '');
        $kept = $make('5550100705', 'inbound', 'Kept name');
        $destination = DB::table('inbound_destinations')->insertGetId(['organization_id' => $this->org, 'kind' => 'did', 'code' => 'did_5550100701', 'name' => '+15550100701', 'status' => 'approved']);
        DB::table('configuration_records')->insert(['organization_id' => $this->org, 'kind' => 'did-vicidial', 'name' => (string) $destination, 'version' => 1, 'created_at' => now(), 'updated_at' => now(),
            'fields' => json_encode(['did_description' => 'Medicare main line'])]);

        $this->assertGreaterThanOrEqual(4, (new \App\Modules\Campaigns\CampaignDidNames())->backfill());

        $name = fn (int $id): ?string => DB::table('campaign_dids')->where('id', $id)->value('name');
        $this->assertSame('Medicare main line', $name($described));
        $this->assertSame('Jr Closer', $name($first));
        $this->assertSame('Jr Closer 2', $name($second));
        $this->assertSame('Inbound', $name($inbound));
        $this->assertSame('Kept name', $name($kept));
        $this->assertSame(0, (new \App\Modules\Campaigns\CampaignDidNames())->backfill() > 0 ? 1 : 0, 'a second run changes nothing');
    }

    public function test_only_a_campaign_manager_can_add_numbers(): void
    {
        [$super, $organization] = $this->member();
        $this->org = $organization->id;
        $this->asMember($super);
        $agent = User::find($this->agent('agent', '2101', null));
        $this->app['auth']->forgetGuards();
        $this->actingAs($agent, 'web')->withSession(['identity.version' => $agent->session_version, 'identity.expires_at' => now()->addHour()->timestamp]);
        $this->postJson('/api/v1/organizations/'.$this->org.'/campaign-dids', ['did' => '5550100444', 'scope' => 'inbound'])->assertForbidden();
    }

    public function test_a_number_can_name_the_sip_trunk_whose_ip_is_allowed(): void
    {
        [$super, $organization] = $this->member();
        $this->org = $organization->id;
        $this->asMember($super);
        $base = '/api/v1/organizations/'.$this->org;
        $profile = ['group_id' => 1, 'driver' => 'PJSIP', 'peer' => 'Other SIP peer', 'host' => '203.0.113.10', 'port' => 5080, 'transport' => 'TCP', 'auth' => 'IP allowlist',
            'codec' => 'PCMU', 'dtmf' => 'RFC4733', 'media' => 'RTP', 'three_way' => 'disabled', 'channel_limit' => 1, 'status' => 'ready'];
        $this->postJson($base.'/carrier-assets', ['name' => 'Connectivo', 'code' => 'TRK-CONN', 'kind' => 'carrier', 'profile' => $profile])->assertCreated();
        $this->postJson($base.'/campaign-dids', ['did' => '5550100555', 'scope' => 'inbound', 'carrier_code' => 'TRK-NONE'])->assertUnprocessable();
        $this->postJson($base.'/campaign-dids', ['did' => '5550100555', 'scope' => 'inbound', 'carrier_code' => 'TRK-CONN'])->assertCreated()->assertJsonPath('data.carrier_code', 'TRK-CONN');
        $this->getJson($base.'/campaign-dids')->assertOk()->assertJsonPath('data.0.carrier_code', 'TRK-CONN');
    }

    public function test_a_number_can_be_allowed_from_several_ips_and_edited_later(): void
    {
        [$super, $organization] = $this->member();
        $this->org = $organization->id;
        $this->asMember($super);
        $base = '/api/v1/organizations/'.$this->org;
        $profile = ['group_id' => 1, 'driver' => 'PJSIP', 'peer' => 'Other SIP peer', 'port' => 5060, 'transport' => 'UDP', 'auth' => 'IP allowlist',
            'codec' => 'PCMU', 'dtmf' => 'RFC4733', 'media' => 'RTP', 'three_way' => 'disabled', 'channel_limit' => 1, 'status' => 'ready'];
        foreach (['TRK-A' => '203.0.113.10', 'TRK-B' => '203.0.113.11', 'TRK-C' => '203.0.113.12'] as $code => $host) {
            $this->postJson($base.'/carrier-assets', ['name' => $code, 'code' => $code, 'kind' => 'carrier', 'profile' => $profile + ['host' => $host]])->assertCreated();
        }
        $id = $this->postJson($base.'/campaign-dids', ['did' => '5550100777', 'scope' => 'inbound', 'carrier_codes' => ['TRK-A', 'TRK-B']])
            ->assertCreated()->assertJsonPath('data.carrier_codes', ['TRK-A', 'TRK-B'])->assertJsonPath('data.carrier_code', 'TRK-A')->json('data.id');
        $this->patchJson($base.'/campaign-dids/'.$id, ['carrier_codes' => ['TRK-B', 'TRK-C', 'TRK-NONE']])->assertUnprocessable();
        $this->patchJson($base.'/campaign-dids/'.$id, ['carrier_codes' => ['TRK-B', 'TRK-C'], 'did' => '(555) 010-0888'])->assertOk()
            ->assertJsonPath('data.carrier_codes', ['TRK-B', 'TRK-C'])->assertJsonPath('data.did', '5550100888');
        $this->getJson($base.'/campaign-dids')->assertOk()->assertJsonPath('data.0.carrier_codes', ['TRK-B', 'TRK-C']);
        $this->patchJson($base.'/campaign-dids/'.$id, ['carrier_codes' => []])->assertOk()->assertJsonPath('data.carrier_codes', [])->assertJsonPath('data.carrier_code', null);
        $other = $this->postJson($base.'/campaign-dids', ['did' => '5550100999', 'scope' => 'inbound'])->assertCreated()->json('data.id');
        $this->patchJson($base.'/campaign-dids/'.$other, ['did' => '5550100888'])->assertUnprocessable();
        $this->patchJson($base.'/campaign-dids/999999', ['did' => '5550100123'])->assertNotFound();
    }

    public function test_a_new_user_can_be_given_an_unassigned_number_and_it_leaves_the_list(): void
    {
        [$super, $organization] = $this->member();
        $this->org = $organization->id;
        $this->asMember($super);
        $base = '/api/v1/organizations/'.$this->org;
        foreach (['5550100901', '5550100902', '5550100903'] as $number) {
            DB::table('inbound_destinations')->insert(['organization_id' => $this->org, 'kind' => 'did', 'code' => 'did_'.$number, 'name' => '+'.$number, 'status' => 'approved']);
        }
        // 5550100902 is the caller ID of an extension, 5550100903 belongs to a campaign: neither is free.
        $this->agent('agent', '2101', null);
        DB::table('configuration_records')->where('organization_id', $this->org)->where('kind', 'extension-profiles')->update(['fields' => DB::raw("fields::jsonb || '{\"caller_id\": \"5550100902\"}'::jsonb")]);
        $this->postJson($base.'/campaign-dids', ['did' => '5550100903', 'scope' => 'inbound'])->assertCreated();
        $this->getJson($base.'/unassigned-dids')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.number', '5550100901');

        // A free extension for the new user.
        DB::table('carrier_assets')->insert(['organization_id' => $this->org, 'code' => 'EP2102', 'kind' => 'endpoint', 'name' => 'Line 2102']);
        DB::table('configuration_records')->insert(['organization_id' => $this->org, 'kind' => 'extension-profiles', 'name' => 'Line 2102', 'version' => 1, 'created_at' => now(), 'updated_at' => now(),
            'fields' => json_encode(['softphone' => 'Yes', 'status' => 'Active', 'number' => '2102', 'asset_code' => 'EP2102'])]);
        $user = ['name' => 'New Agent', 'email' => 'did.'.Str::lower(Str::random(6)).'@goconnectivo.com', 'password' => 'Agent-12345678', 'role' => 'agent', 'organization_id' => $this->org];
        $this->postJson('/api/v1/identity/users', $user + ['did' => '5550100902'])->assertUnprocessable()->assertJsonValidationErrors('did', 'error.details');
        $created = $this->postJson('/api/v1/identity/users', $user + ['did' => '5550100901'])->assertCreated()->json('data.id');
        $line = DB::table('configuration_records')->where('organization_id', $this->org)->where('kind', 'extension-profiles')->where('fields->number', '2102')->first();
        $fields = json_decode($line->fields, true);
        self::assertSame($created, $fields['assigned_user_id']);
        self::assertSame('5550100901', $fields['caller_id']);
        $route = DB::table('configuration_records')->where('organization_id', $this->org)->where('kind', 'did-preferences')->first();
        self::assertSame(['extension', $line->id], [json_decode($route->fields, true)['route_type'], json_decode($route->fields, true)['route_id']]);
        $this->getJson($base.'/unassigned-dids')->assertOk()->assertJsonCount(0, 'data');
        $again = ['email' => 'did.'.Str::lower(Str::random(6)).'@goconnectivo.com'] + $user;
        $this->postJson('/api/v1/identity/users', $again + ['did' => '5550100901'])->assertUnprocessable();
    }

    public function test_a_new_team_lead_can_get_a_line_of_their_own_to_listen_with(): void
    {
        [$super, $organization] = $this->member();
        $this->org = $organization->id;
        $this->asMember($super);
        $lead = ['name' => 'Lead Line', 'email' => 'lead.'.Str::lower(Str::random(6)).'@goconnectivo.com', 'password' => 'Lead-12345678', 'role' => 'team_lead', 'organization_id' => $this->org, 'extension_number' => '3201'];
        $created = $this->postJson('/api/v1/identity/users', $lead)->assertCreated()->json('data.id');
        $line = \App\Modules\Workspace\ConfigurationRecord::where('organization_id', $this->org)->where('kind', 'extension-profiles')->where('fields->number', '3201')->first();
        $this->assertNotNull($line);
        $this->assertSame($created, (int) $line->fields['assigned_user_id']);
        $this->assertSame('Yes', $line->fields['softphone']);
        // Without a typed number the next free extension is given automatically.
        unset($lead['extension_number']);
        $auto = $this->postJson('/api/v1/identity/users', ['email' => 'auto.'.Str::lower(Str::random(6)).'@goconnectivo.com', 'name' => 'Auto Lead'] + $lead)->assertCreated()->json('data.id');
        $given = \App\Modules\Workspace\ConfigurationRecord::where('organization_id', $this->org)->where('kind', 'extension-profiles')->where('fields->assigned_user_id', $auto)->first();
        $this->assertNotNull($given);
        $this->assertSame('3202', $given->fields['number']);
    }

    public function test_a_new_agent_gets_its_own_inbound_and_outbound_numbers_and_a_new_extension_number(): void
    {
        [$super, $organization] = $this->member();
        $this->org = $organization->id;
        $this->asMember($super);
        $base = '/api/v1/organizations/'.$this->org;
        foreach (['5550100911', '5550100912', '5550100913'] as $number) {
            DB::table('inbound_destinations')->insert(['organization_id' => $this->org, 'kind' => 'did', 'code' => 'did_'.$number, 'name' => '+'.$number, 'status' => 'approved']);
        }
        $this->agent('agent', '3001', null);
        $this->getJson($base.'/next-extension')->assertOk()->assertJsonPath('data.number', '3002');
        $user = ['name' => 'Typed Agent', 'email' => 'did.'.Str::lower(Str::random(6)).'@goconnectivo.com', 'password' => 'Agent-12345678', 'role' => 'agent', 'organization_id' => $this->org];
        // 3001 belongs to somebody; a number that is not in the inventory is refused for the outbound side.
        $this->postJson('/api/v1/identity/users', $user + ['extension_number' => '3001'])->assertUnprocessable()->assertJsonValidationErrors('extension_number', 'error.details');
        // A number that is in the inventory but not approved is refused too.
        DB::table('inbound_destinations')->insert(['organization_id' => $this->org, 'kind' => 'did', 'code' => 'did_5550199999', 'name' => '+5550199999', 'status' => 'draft']);
        $this->postJson('/api/v1/identity/users', $user + ['extension_number' => '3002', 'outbound_did' => '5550199999'])->assertUnprocessable()->assertJsonValidationErrors('outbound_did', 'error.details');
        self::assertSame(0, DB::table('carrier_assets')->where('organization_id', $this->org)->where('code', 'EXT-3002')->count());
        $created = $this->postJson('/api/v1/identity/users', $user + ['extension_number' => '3002', 'inbound_did' => '5550100911', 'outbound_did' => '5550100912'])->assertCreated()->json('data.id');
        $line = DB::table('configuration_records')->where('organization_id', $this->org)->where('kind', 'extension-profiles')->where('fields->number', '3002')->first();
        $fields = json_decode($line->fields, true);
        self::assertSame([$created, '5550100912', 'EXT-3002'], [$fields['assigned_user_id'], $fields['caller_id'], $fields['asset_code']]);
        self::assertSame(1, DB::table('carrier_assets')->where('organization_id', $this->org)->where('code', 'EXT-3002')->where('kind', 'endpoint')->count());
        $routes = DB::table('configuration_records')->where('organization_id', $this->org)->where('kind', 'did-preferences')->get();
        self::assertCount(1, $routes);
        self::assertSame($line->id, json_decode($routes[0]->fields, true)['route_id']);
        $this->getJson($base.'/unassigned-dids')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.number', '5550100913');
        $this->getJson($base.'/next-extension')->assertOk()->assertJsonPath('data.number', '3003');
        // The new agent is also listed under Manage Agents, with its extension.
        $listed = collect($this->getJson($base.'/agents')->assertOk()->json('data'))->firstWhere('user_id', $created);
        self::assertSame(['Typed Agent', 'mock:'.$this->org.':user-'.$created, '3002'], [$listed['name'], $listed['provider_id'], $listed['extension']]);
    }

    public function test_a_number_typed_for_a_new_agent_is_added_to_the_inventory_and_can_serve_both_directions(): void
    {
        [$super, $organization] = $this->member();
        $this->org = $organization->id;
        $this->asMember($super);
        $base = '/api/v1/organizations/'.$this->org;
        $user = ['name' => 'Same Number', 'email' => 'same.'.Str::lower(Str::random(6)).'@goconnectivo.com', 'password' => 'Agent-12345678', 'role' => 'agent', 'organization_id' => $this->org];
        self::assertSame(0, DB::table('inbound_destinations')->where('organization_id', $this->org)->count());
        $created = $this->postJson('/api/v1/identity/users', $user + ['extension_number' => '3101', 'inbound_did' => '17609579620', 'outbound_did' => '17609579620'])->assertCreated()->json('data.id');
        $row = DB::table('inbound_destinations')->where('organization_id', $this->org)->first();
        self::assertSame(['did_7609579620', 'approved', 'did'], [$row->code, $row->status, $row->kind]);
        $line = DB::table('configuration_records')->where('organization_id', $this->org)->where('kind', 'extension-profiles')->where('fields->number', '3101')->first();
        self::assertSame([$created, '7609579620'], [json_decode($line->fields, true)['assigned_user_id'], json_decode($line->fields, true)['caller_id']]);
        $route = DB::table('configuration_records')->where('organization_id', $this->org)->where('kind', 'did-preferences')->first();
        self::assertSame($line->id, json_decode($route->fields, true)['route_id']);
        // Now that somebody uses it, another agent cannot take the same number.
        $this->postJson('/api/v1/identity/users', ['email' => 'again.'.Str::lower(Str::random(6)).'@goconnectivo.com'] + $user + ['extension_number' => '3102', 'inbound_did' => '17609579620'])
            ->assertUnprocessable()->assertJsonValidationErrors('inbound_did', 'error.details');
        self::assertSame(1, DB::table('inbound_destinations')->where('organization_id', $this->org)->count());
    }

    public function test_deleting_an_agent_frees_the_extension_and_both_numbers_for_the_next_user(): void
    {
        [$super, $organization] = $this->member();
        $this->org = $organization->id;
        $this->asMember($super);
        $base = '/api/v1/organizations/'.$this->org;
        foreach (['5550100911', '5550100912'] as $number) {
            DB::table('inbound_destinations')->insert(['organization_id' => $this->org, 'kind' => 'did', 'code' => 'did_'.$number, 'name' => '+'.$number, 'status' => 'approved']);
        }
        $user = ['name' => 'Leaver', 'email' => 'did.'.Str::lower(Str::random(6)).'@goconnectivo.com', 'password' => 'Agent-12345678', 'role' => 'agent', 'organization_id' => $this->org];
        $first = $this->postJson('/api/v1/identity/users', $user + ['extension_number' => '3002', 'inbound_did' => '5550100911', 'outbound_did' => '5550100912'])->assertCreated()->json('data.id');
        $this->getJson($base.'/unassigned-dids')->assertOk()->assertJsonCount(0, 'data');

        $this->deleteJson('/api/v1/identity/users/'.$first.'/account')->assertOk();

        // Both numbers are free again, the extension has no owner and no caller ID, and nothing routes to it any more.
        $this->getJson($base.'/unassigned-dids')->assertOk()->assertJsonCount(2, 'data');
        $line = json_decode((string) DB::table('configuration_records')->where('organization_id', $this->org)->where('kind', 'extension-profiles')->where('fields->number', '3002')->value('fields'), true);
        self::assertArrayNotHasKey('assigned_user_id', $line);
        self::assertArrayNotHasKey('caller_id', $line);
        foreach (DB::table('configuration_records')->where('organization_id', $this->org)->where('kind', 'did-preferences')->get() as $route) {
            self::assertArrayNotHasKey('route_type', json_decode($route->fields, true));
        }
        // The next user can take the same numbers.
        $this->postJson('/api/v1/identity/users', ['email' => 'again.'.Str::lower(Str::random(6)).'@goconnectivo.com'] + $user + ['extension_number' => '3002', 'inbound_did' => '5550100911', 'outbound_did' => '5550100912'])->assertCreated();
    }
}
