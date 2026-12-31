<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Modules\Agents\ExtensionRouting;
use App\Modules\CallControl\LiveCallTracker;
use App\Modules\CallControl\MediaController;
use App\Modules\Identity\User;
use App\Modules\Organizations\Organization;
use App\Modules\Provider\CallProvider;
use App\Modules\Workspace\ConfigurationRecord;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

final class SoftphoneControlTest extends TestCase
{
    use DatabaseTransactions;

    private Organization $org;
    private User $user;
    private \ArrayObject $sent;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $this->org = Organization::create(['name' => (string) Str::uuid()]);
        $this->user = User::create(['name' => 'Synthetic', 'email' => Str::uuid().'@example.test', 'password' => Str::random(40), 'platform_role' => 'admin'])->refresh();
        $this->org->members()->attach($this->user, ['role' => 'owner']);
        $this->app['auth']->forgetGuards();
        $this->actingAs($this->user, 'web')->withSession(['identity.version' => $this->user->session_version, 'identity.expires_at' => now()->addHour()->timestamp]);
        foreach ([['1001', $this->user->id], ['1002', $this->signedInPerson()]] as [$number, $user]) {
            DB::table('carrier_assets')->insert(['organization_id' => $this->org->id, 'code' => 'EP'.$number, 'kind' => 'endpoint', 'name' => 'Phone '.$number]);
            ConfigurationRecord::forceCreate(['organization_id' => $this->org->id, 'kind' => 'extension-profiles', 'name' => 'Phone '.$number, 'version' => 1,
                'fields' => array_filter(['assigned_user_id' => $user, 'softphone' => 'Yes', 'status' => 'Active', 'number' => $number, 'asset_code' => 'EP'.$number, 'caller_id' => $number === '1001' ? '4425293660' : ''])]);
        }
        $this->sent = new \ArrayObject();
        $this->app->bind(CallProvider::class, fn () => new class($this->sent) implements CallProvider {
            public function __construct(private \ArrayObject $sent) {}

            public function supports(string $operation): bool
            {
                return true;
            }

            public function perform(int $organizationId, string $operation, array $parameters): array
            {
                $this->sent->append([$operation, $parameters]);

                return ['mode' => 'live', 'dispatched' => true, 'provider_ref' => 'test'];
            }
        });
    }

    /** A second member signed in on this extension, so a transfer to it is allowed (it is online and free). */
    private function signedInPerson(): int
    {
        $person = User::create(['name' => 'Colleague '.Str::random(4), 'email' => Str::uuid().'@example.test', 'password' => Str::random(40), 'platform_role' => 'agent'])->refresh();
        $this->org->members()->attach($person, ['role' => 'viewer']);
        DB::table('sessions')->insert(['id' => Str::random(40), 'user_id' => $person->id, 'payload' => '', 'last_activity' => now()->timestamp]);

        return (int) $person->id;
    }

    private function url(string $path): string
    {
        return '/api/v1/organizations/'.$this->org->id.'/softphone/'.$path;
    }

    /** @param array<string, string> $event */
    private function event(array $event): void
    {
        $this->app->make(LiveCallTracker::class)->handle($event + ['Linkedid' => '1796754745.12']);
    }

    private function connect(): void
    {
        $this->event(['Event' => 'DialBegin', 'Channel' => 'PJSIP/1001-0000000a', 'DestChannel' => 'PJSIP/connectivo-0000000b']);
        $this->event(['Event' => 'DialEnd', 'Channel' => 'PJSIP/1001-0000000a', 'DestChannel' => 'PJSIP/connectivo-0000000b', 'DialStatus' => 'ANSWER']);
    }

    public function test_a_warm_transfer_consults_then_joins_all_three_and_the_agent_can_leave(): void
    {
        $this->connect();
        $start = $this->postJson($this->url('warm-transfer'), ['extension' => '1002'])->assertOk()->assertJsonPath('data.dispatched', true)->assertJsonPath('data.state', 'consulting');
        [$operation, $input] = $this->sent[0];
        self::assertSame('warm-start', $operation);
        self::assertSame('PJSIP/connectivo-0000000b', $input['channel'], 'the customer is the carrier leg');
        self::assertSame('PJSIP/1001-0000000a', $input['agent_channel']);
        self::assertSame('1002', $input['extension']);
        self::assertMatchesRegularExpression('/^c-[0-9a-f]{10}$/', $input['room']);
        self::assertNotNull($start->json('data.id'));

        $this->postJson($this->url('warm-transfer'), ['extension' => '1002'])->assertStatus(409);
        $this->getJson($this->url('warm-transfer'))->assertOk()->assertJsonPath('data.state', 'consulting')->assertJsonPath('data.consult_joined', false);
        // The consulted agent answers and joins the consult room.
        $this->event(['Event' => 'ConfbridgeJoin', 'Conference' => $input['room'], 'Channel' => 'PJSIP/1002-0000000c']);
        $this->getJson($this->url('warm-transfer'))->assertOk()->assertJsonPath('data.consult_joined', true);

        $this->postJson($this->url('warm-transfer/merge'))->assertOk()->assertJsonPath('data.state', 'conference');
        [$merge, $merged] = $this->sent[1];
        self::assertSame('warm-merge', $merge);
        self::assertSame($input['room'], $merged['room']);
        self::assertSame('PJSIP/connectivo-0000000b', $merged['channel']);
        $this->getJson($this->url('warm-transfer'))->assertJsonPath('data.state', 'conference');
        // The agent leaves: the call server hangs up the agent's leg only, so the call stays active for the other two.
        $this->event(['Event' => 'Hangup', 'Channel' => 'PJSIP/1001-0000000a']);
        self::assertSame('active', DB::table('call_records')->where('organization_id', $this->org->id)->value('state'));
    }

    public function test_a_warm_transfer_to_an_outside_number_rings_it_through_the_trunk_into_the_consult_room(): void
    {
        $this->connect();
        $this->postJson($this->url('warm-transfer'), ['number' => '5550102030'])->assertStatus(409);
        config(['dialer.outside_transfer_dialplan' => true]);
        $this->postJson($this->url('warm-transfer'), ['number' => '5550102030', 'extension' => '1002'])->assertUnprocessable();
        self::assertCount(0, $this->sent);

        $this->postJson($this->url('warm-transfer'), ['number' => '5550102030'])->assertOk()
            ->assertJsonPath('data.state', 'consulting')->assertJsonPath('data.connect', 'RINGING');
        [$operation, $input] = $this->sent[0];
        self::assertSame('warm-start', $operation);
        self::assertSame('15550102030', $input['destination']);
        self::assertSame('4425293660', $input['caller_id']);
        self::assertSame('PJSIP/connectivo-0000000b', $input['channel']);
        self::assertArrayNotHasKey('extension', $input);
        $this->postJson($this->url('warm-transfer'), ['number' => '5550102030'])->assertStatus(409);
        $this->getJson($this->url('warm-transfer'))->assertJsonPath('data.extension', '15550102030')->assertJsonPath('data.consult_joined', false);

        // The outside person answers: their trunk channel joins the consult room, and cancelling hangs up that leg.
        $this->event(['Event' => 'ConfbridgeJoin', 'Conference' => $input['room'], 'Channel' => 'PJSIP/1001-0000000a']);
        $this->getJson($this->url('warm-transfer'))->assertJsonPath('data.consult_joined', false);
        $this->event(['Event' => 'ConfbridgeJoin', 'Conference' => $input['room'], 'Channel' => 'PJSIP/connectivo-0000000d']);
        $this->getJson($this->url('warm-transfer'))->assertJsonPath('data.consult_joined', true);
        $this->postJson($this->url('warm-transfer/cancel'))->assertOk()->assertJsonPath('data.state', 'none');
        self::assertSame(['warm-cancel', 'PJSIP/connectivo-0000000d'], [$this->sent[1][0], $this->sent[1][1]['consult_channel']]);
        self::assertSame('15550102030', json_decode((string) DB::table('call_control_actions')->where('operation', 'warm-start')
            ->where('organization_id', $this->org->id)->value('parameters'), true)['number']);
    }

    public function test_cancelling_the_consult_returns_the_customer_and_hangs_up_the_consulted_agent(): void
    {
        $this->connect();
        $this->postJson($this->url('warm-transfer'), ['extension' => '1002'])->assertOk();
        $room = $this->sent[0][1]['room'];
        $this->event(['Event' => 'ConfbridgeJoin', 'Conference' => $room, 'Channel' => 'PJSIP/1002-0000000c']);
        $this->postJson($this->url('warm-transfer/cancel'))->assertOk()->assertJsonPath('data.state', 'none');
        [$operation, $input] = $this->sent[1];
        self::assertSame('warm-cancel', $operation);
        self::assertSame('PJSIP/1002-0000000c', $input['consult_channel']);
        $this->getJson($this->url('warm-transfer'))->assertJsonPath('data.state', 'none');
        $this->event(['Event' => 'ConfbridgeLeave', 'Conference' => $room, 'Channel' => 'PJSIP/1002-0000000c']);
        self::assertSame([], Cache::get('confbridge:'.$room));
    }

    public function test_a_consult_to_one_of_our_own_numbers_rings_its_extension_directly(): void
    {
        $this->connect();
        $line = ConfigurationRecord::where('organization_id', $this->org->id)->where('kind', 'extension-profiles')->where('fields->number', '1002')->firstOrFail();
        $id = DB::table('inbound_destinations')->insertGetId(['organization_id' => $this->org->id, 'name' => 'Own', 'code' => 'did_19895753187', 'kind' => 'did', 'status' => 'approved']);
        ConfigurationRecord::forceCreate(['organization_id' => $this->org->id, 'kind' => 'did-preferences', 'name' => (string) $id, 'version' => 1,
            'fields' => ['active' => true, 'route_type' => 'extension', 'route_id' => $line->id]]);
        config(['dialer.outside_transfer_dialplan' => true]);
        $this->postJson($this->url('warm-transfer'), ['number' => '9895753187'])->assertOk()->assertJsonPath('data.state', 'consulting');
        [$operation, $input] = $this->sent[0];
        self::assertSame('warm-start', $operation);
        self::assertSame('1002', $input['extension']);
        self::assertArrayNotHasKey('destination', $input, 'no trip out through the carrier and back');
        $this->getJson($this->url('warm-transfer'))->assertJsonPath('data.extension', '1002');
    }

    public function test_cancelling_while_the_consulted_extension_still_rings_ends_only_that_ringing_leg(): void
    {
        $this->connect();
        $this->postJson($this->url('warm-transfer'), ['extension' => '1002'])->assertOk();
        // The consulted extension rings but has not joined the room: its leg is known only from the call server's events.
        $this->event(['Event' => 'DialBegin', 'Channel' => 'PJSIP/1001-0000000a', 'DestChannel' => 'PJSIP/1002-0000000c']);
        $this->postJson($this->url('warm-transfer/cancel'))->assertOk()->assertJsonPath('data.state', 'none');
        [$operation, $input] = $this->sent[1];
        self::assertSame('warm-cancel', $operation);
        self::assertSame('PJSIP/1002-0000000c', $input['consult_channel']);
        self::assertNotSame($input['channel'], $input['consult_channel'], 'the customer is never the leg that is hung up');
        self::assertNotSame('PJSIP/1001-0000000a', $input['consult_channel'], 'the agent is never the leg that is hung up');
    }

    public function test_dial_settings_decide_whether_a_junior_to_senior_transfer_rings_or_connects_directly(): void
    {
        $branch = DB::table('organization_branches')->insertGetId(['organization_id' => $this->org->id, 'name' => 'Main']);
        $junior = DB::table('organization_teams')->insertGetId(['organization_id' => $this->org->id, 'branch_id' => $branch, 'name' => 'Juniors']);
        $senior = DB::table('organization_teams')->insertGetId(['organization_id' => $this->org->id, 'branch_id' => $branch, 'name' => 'Seniors']);
        $boss = User::create(['name' => 'Senior', 'email' => Str::uuid().'@example.test', 'password' => Str::random(40), 'platform_role' => 'operator'])->refresh();
        $this->org->members()->attach($boss, ['role' => 'viewer']);
        DB::table('organization_memberships')->where('organization_id', $this->org->id)->where('user_id', $this->user->id)->update(['team_id' => $junior]);
        DB::table('organization_memberships')->where('organization_id', $this->org->id)->where('user_id', $boss->id)->update(['team_id' => $senior]);
        // The synthetic member is a regular (non super admin) agent working one campaign; 1002 belongs to the senior.
        DB::table('users')->where('id', $this->user->id)->update(['platform_role' => 'agent']);
        ConfigurationRecord::where('organization_id', $this->org->id)->where('fields->number', '1002')->each(fn ($r) => $r->forceFill(['fields' => [...$r->fields, 'assigned_user_id' => $boss->id]])->save());
        // The senior is signed in, so the consult target counts as available.
        DB::table('sessions')->insert(['id' => Str::random(40), 'user_id' => $boss->id, 'payload' => '', 'last_activity' => time()]);
        $campaign = DB::table('campaigns')->insertGetId(['organization_id' => $this->org->id, 'code' => 'SALES', 'name' => 'Sales', 'kind' => 'service', 'provider_key' => 'agents', 'current_version' => 0]);
        DB::table('campaign_assignments')->insert(['organization_id' => $this->org->id, 'user_id' => $this->user->id, 'campaign_id' => $campaign, 'created_at' => now()]);
        // The Transfer page sends Sales to the seniors' campaign, so the senior is a valid transfer target.
        $seniors = DB::table('campaigns')->insertGetId(['organization_id' => $this->org->id, 'code' => 'SENIORS', 'name' => 'Seniors', 'kind' => 'service', 'provider_key' => 'seniors', 'current_version' => 0]);
        DB::table('campaign_assignments')->insert(['organization_id' => $this->org->id, 'user_id' => $boss->id, 'campaign_id' => $seniors, 'created_at' => now()]);
        DB::table('campaign_transfer_routes')->insert(['organization_id' => $this->org->id, 'source_campaign_id' => $campaign, 'target_campaign_id' => $seniors, 'created_at' => now(), 'updated_at' => now()]);
        $group = fn (array $settings) => DB::table('admin_records')->updateOrInsert(['organization_id' => $this->org->id, 'kind' => 'campaign_group', 'code' => 'G1'],
            ['name' => 'G', 'settings' => json_encode($settings + ['active' => 'Y', 'campaigns' => (string) $campaign, 'junior_groups' => (string) $junior, 'senior_groups' => (string) $senior]), 'revision' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $this->app['auth']->forgetGuards();
        $this->actingAs(User::find($this->user->id), 'web')->withSession(['identity.version' => User::find($this->user->id)->session_version, 'identity.expires_at' => now()->addHour()->timestamp]);

        // No group yet: the consult rings, as it always did.
        $this->connect();
        $this->postJson($this->url('warm-transfer'), ['extension' => '1002'])->assertOk()->assertJsonPath('data.connect', 'RINGING');
        self::assertSame('RINGING', $this->sent[0][1]['connect']);
        $this->postJson($this->url('warm-transfer/cancel'))->assertOk();

        // Direct for the group: the junior's transfer to the senior connects by itself.
        $group(['transfer_connect' => 'DIRECT']);
        $this->postJson($this->url('warm-transfer'), ['extension' => '1002'])->assertOk()->assertJsonPath('data.connect', 'DIRECT');
        self::assertSame('DIRECT', $this->sent[2][1]['connect']);
        $this->postJson($this->url('warm-transfer/cancel'))->assertOk();

        // The campaign's own choice wins over the group default.
        $group(['transfer_connect' => 'DIRECT', 'campaign_modes' => $campaign.'=RINGING']);
        $this->postJson($this->url('warm-transfer'), ['extension' => '1002'])->assertOk()->assertJsonPath('data.connect', 'RINGING');
        $this->postJson($this->url('warm-transfer/cancel'))->assertOk();

        // A transfer to someone who is not in a senior group is not covered by the rule.
        $group(['transfer_connect' => 'DIRECT', 'senior_groups' => (string) $junior]);
        $this->postJson($this->url('warm-transfer'), ['extension' => '1002'])->assertOk()->assertJsonPath('data.connect', 'RINGING');
    }

    public function test_the_transfer_panel_lists_the_named_numbers_of_the_agents_user_group_then_campaign(): void
    {
        $this->getJson($this->url('transfer-targets'))->assertOk()->assertJsonPath('data.contacts', []);
        $fe = DB::table('campaigns')->insertGetId(['organization_id' => $this->org->id, 'code' => 'FE', 'name' => 'FE', 'kind' => 'service', 'provider_key' => 'fe', 'current_version' => 0]);
        $closers = DB::table('campaigns')->insertGetId(['organization_id' => $this->org->id, 'parent_id' => $fe, 'code' => 'FEJC', 'name' => 'Jr Closer', 'kind' => 'service', 'provider_key' => 'fe-jc', 'current_version' => 0]);
        $elsewhere = DB::table('campaigns')->insertGetId(['organization_id' => $this->org->id, 'code' => 'ELSE', 'name' => 'Else', 'kind' => 'service', 'provider_key' => 'else', 'current_version' => 0]);
        DB::table('campaign_assignments')->insert(['organization_id' => $this->org->id, 'user_id' => $this->user->id, 'campaign_id' => $closers, 'created_at' => now()]);
        $add = fn (int $campaign, string $name, string $number, int $position) => DB::table('campaign_transfer_contacts')->insert(['organization_id' => $this->org->id,
            'campaign_id' => $campaign, 'name' => $name, 'number' => $number, 'position' => $position, 'created_at' => now(), 'updated_at' => now()]);
        $add($fe, 'Campaign desk', '5550100001', 0);
        $add($fe, 'Shared', '5550100002', 1);
        $add($closers, 'Group desk', '5550100003', 0);
        $add($closers, 'Shared (group)', '5550100002', 1);
        $add($elsewhere, 'Not mine', '5550100009', 0);

        // The user group's own numbers come first; a number also on the campaign is listed once, with the group's name.
        // The agent's screen gets the names only, never the numbers.
        $targets = $this->getJson($this->url('transfer-targets'))->assertOk()->assertJsonCount(3, 'data.contacts')
            ->assertJsonPath('data.contacts.0.name', 'Group desk')->assertJsonPath('data.contacts.1.name', 'Shared (group)')->assertJsonPath('data.contacts.2.name', 'Campaign desk');
        self::assertStringNotContainsString('555010000', $targets->getContent());
        $id = fn (string $name): int => (int) collect($targets->json('data.contacts'))->firstWhere('name', $name)['id'];
        $mineOnly = (int) DB::table('campaign_transfer_contacts')->where('campaign_id', $elsewhere)->value('id');

        // The agent transfers by id: the server dials the number and answers with the name only.
        $this->connect();
        config(['dialer.outside_transfer_dialplan' => true]);
        $this->postJson($this->url('transfer'), ['contact' => $mineOnly])->assertUnprocessable();
        $this->postJson($this->url('transfer'), ['contact' => $id('Group desk'), 'number' => '5550102030'])->assertUnprocessable();
        $this->postJson($this->url('transfer'), ['contact' => $id('Group desk'), 'campaign' => true])->assertUnprocessable();
        $this->postJson($this->url('transfer'), ['contact' => 'x'])->assertUnprocessable();
        self::assertCount(0, $this->sent);

        $warm = $this->postJson($this->url('warm-transfer'), ['contact' => $id('Campaign desk')])->assertOk()->assertJsonPath('data.state', 'consulting');
        self::assertSame(['warm-start', '15550100001'], [$this->sent[0][0], $this->sent[0][1]['destination']]);
        self::assertStringNotContainsString('5550100001', $warm->getContent());
        $state = $this->getJson($this->url('warm-transfer'))->assertOk()->assertJsonPath('data.state', 'consulting')->assertJsonPath('data.extension', null);
        self::assertStringNotContainsString('5550100001', $state->getContent());
        $cancel = $this->postJson($this->url('warm-transfer/cancel'))->assertOk()->assertJsonPath('data.extension', null);
        self::assertStringNotContainsString('5550100001', $cancel->getContent());

        $moved = $this->postJson($this->url('transfer'), ['contact' => $id('Group desk')])->assertOk()->assertJsonPath('data.contact', 'Group desk')->assertJsonMissingPath('data.number');
        self::assertStringNotContainsString('5550100003', $moved->getContent());
        self::assertSame('transfer-out', $this->sent[2][0]);
        self::assertSame('15550100003', $this->sent[2][1]['destination']);
    }

    public function test_the_presets_screen_adds_named_numbers_to_the_transfer_panel_and_hide_number_decides_if_the_number_shows(): void
    {
        $campaign = fn (?int $parent, string $code, array $presets) => (function () use ($parent, $code, $presets): int {
            $id = DB::table('campaigns')->insertGetId(['organization_id' => $this->org->id, 'parent_id' => $parent, 'code' => $code, 'name' => $code, 'kind' => 'service', 'provider_key' => strtolower($code),
                'current_version' => 1, 'created_at' => now(), 'updated_at' => now()]);
            $version = DB::table('campaign_configuration_versions')->insertGetId(['registry_id' => $id, 'version' => 1, 'base_version' => 0, 'desired_state' => 'active',
                'rollback_plan' => 'none', 'review_state' => 'published', 'author_id' => $this->user->id, 'created_at' => now(), 'updated_at' => now()]);
            DB::table('campaign_version_options')->insert(['version_id' => $version, 'options' => json_encode(['vicidial_tables' => ['presets' => $presets]])]);

            return $id;
        })();
        $parent = $campaign(null, 'MEDI', [['preset_name' => 'Campaign preset', 'preset_number' => '5550100001', 'preset_dtmf' => '', 'preset_hide_number' => 'Y']]);
        $group = $campaign($parent, 'SRV', [
            ['preset_name' => 'Sadam Shah', 'preset_number' => '5550100002', 'preset_dtmf' => '', 'preset_hide_number' => 'Y'],
            ['preset_name' => 'Open desk', 'preset_number' => '5550100003', 'preset_dtmf' => '', 'preset_hide_number' => 'N'],
            ['preset_name' => 'Broken', 'preset_number' => 'abc', 'preset_dtmf' => '', 'preset_hide_number' => 'N'],
            ['preset_name' => 'Formatted', 'preset_number' => '+1 (555) 010-0004', 'preset_dtmf' => '123', 'preset_hide_number' => 'N'],
        ]);
        $elsewhere = $campaign(null, 'ELSE', [['preset_name' => 'Not mine', 'preset_number' => '5550100009', 'preset_dtmf' => '', 'preset_hide_number' => 'N']]);
        DB::table('campaign_assignments')->insert(['organization_id' => $this->org->id, 'user_id' => $this->user->id, 'campaign_id' => $group, 'created_at' => now()]);

        // The user group's presets come first, then the campaign's. Hide number = Y sends the name only; N sends the number as well.
        $targets = $this->getJson($this->url('transfer-targets'))->assertOk()->assertJsonCount(4, 'data.contacts')
            ->assertJsonPath('data.contacts.0.name', 'Sadam Shah')->assertJsonMissingPath('data.contacts.0.number')
            ->assertJsonPath('data.contacts.1.name', 'Open desk')->assertJsonPath('data.contacts.1.number', '5550100003')
            ->assertJsonPath('data.contacts.2.name', 'Formatted')->assertJsonPath('data.contacts.2.number', '15550100004')
            ->assertJsonPath('data.contacts.3.name', 'Campaign preset')->assertJsonMissingPath('data.contacts.3.number');
        self::assertStringNotContainsString('5550100002', $targets->getContent());
        self::assertStringNotContainsString('5550100009', $targets->getContent());
        $id = fn (string $name): int => (int) collect($targets->json('data.contacts'))->firstWhere('name', $name)['id'];

        // The user group switches the campaign's preset off (its Presets screen): its agents no longer get it, their own presets stay.
        $options = json_decode((string) DB::table('campaign_version_options')->whereIn('version_id', DB::table('campaign_configuration_versions')->where('registry_id', $group)->pluck('id'))->value('options'), true);
        $options['vicidial_tables']['presets_off'] = [['preset_name' => 'campaign PRESET']];
        DB::table('campaign_version_options')->whereIn('version_id', DB::table('campaign_configuration_versions')->where('registry_id', $group)->pluck('id'))->update(['options' => json_encode($options)]);
        $this->getJson($this->url('transfer-targets'))->assertOk()->assertJsonCount(3, 'data.contacts')->assertJsonMissing(['name' => 'Campaign preset'])
            ->assertJsonPath('data.contacts.0.name', 'Sadam Shah');

        // A preset is transferred by id like any named number: the server dials it and answers with the name only.
        $this->connect();
        config(['dialer.outside_transfer_dialplan' => true]);
        $moved = $this->postJson($this->url('transfer'), ['contact' => $id('Sadam Shah')])->assertOk()->assertJsonPath('data.contact', 'Sadam Shah')->assertJsonMissingPath('data.number');
        self::assertStringNotContainsString('5550100002', $moved->getContent());
        self::assertSame('15550100002', $this->sent[0][1]['destination']);
        self::assertNotNull($elsewhere);
    }

    public function test_a_campaign_transfer_goes_only_to_the_free_agent_who_has_been_ready_the_longest(): void
    {
        // No transfer route yet: no campaign is offered.
        $this->getJson($this->url('transfer-targets'))->assertOk()->assertJsonPath('data.campaign', null);
        $this->connect();
        $this->postJson($this->url('transfer'), ['campaign' => true])->assertUnprocessable();

        // The agent works in Sales; the Transfer page sends Sales to Closers, where 1002, 1003 and 1004 work.
        DB::table('users')->where('id', $this->user->id)->update(['platform_role' => 'agent']);
        $sales = DB::table('campaigns')->insertGetId(['organization_id' => $this->org->id, 'code' => 'SALES', 'name' => 'Sales', 'kind' => 'service', 'provider_key' => 'agents', 'current_version' => 0]);
        $closers = DB::table('campaigns')->insertGetId(['organization_id' => $this->org->id, 'code' => 'CLOSE', 'name' => 'Closers', 'kind' => 'service', 'provider_key' => 'closers', 'current_version' => 0]);
        DB::table('campaign_assignments')->insert(['organization_id' => $this->org->id, 'user_id' => $this->user->id, 'campaign_id' => $sales, 'created_at' => now()]);
        DB::table('campaign_transfer_routes')->insert(['organization_id' => $this->org->id, 'source_campaign_id' => $sales, 'target_campaign_id' => $closers, 'created_at' => now(), 'updated_at' => now()]);
        $people = ['1002' => (int) ConfigurationRecord::where('organization_id', $this->org->id)->where('fields->number', '1002')->first()->fields['assigned_user_id']];
        foreach (['1003', '1004'] as $number) {
            $people[$number] = $this->signedInPerson();
            DB::table('carrier_assets')->insert(['organization_id' => $this->org->id, 'code' => 'EP'.$number, 'kind' => 'endpoint', 'name' => 'Phone '.$number]);
            ConfigurationRecord::forceCreate(['organization_id' => $this->org->id, 'kind' => 'extension-profiles', 'name' => 'Phone '.$number, 'version' => 1,
                'fields' => ['assigned_user_id' => $people[$number], 'softphone' => 'Yes', 'status' => 'Active', 'number' => $number, 'asset_code' => 'EP'.$number]]);
        }
        foreach ($people as $user) {
            DB::table('campaign_assignments')->insert(['organization_id' => $this->org->id, 'user_id' => $user, 'campaign_id' => $closers, 'created_at' => now()]);
        }
        // 1003 has been Ready for 10 minutes and 1002 for 2; 1004 has waited longest of all but is paused, so it is never chosen.
        $ready = fn (string $number, int $minutes, bool $paused = false) => DB::table('organization_memberships')->where('organization_id', $this->org->id)
            ->where('user_id', $people[$number])->update(['agent_status_at' => now()->subMinutes($minutes), 'agent_paused' => $paused]);
        $ready('1002', 2);
        $ready('1003', 10);
        $ready('1004', 30, true);
        $this->app['auth']->forgetGuards();
        $this->actingAs(User::find($this->user->id), 'web')->withSession(['identity.version' => User::find($this->user->id)->session_version, 'identity.expires_at' => now()->addHour()->timestamp]);

        $targets = $this->getJson($this->url('transfer-targets'))->assertOk()->assertJsonPath('data.campaign.name', 'Closers')
            ->assertJsonPath('data.campaign.free', 2)->assertJsonPath('data.campaign.next.number', '1003')->assertJsonPath('data.campaign.next.name', 'Phone 1003');
        self::assertGreaterThanOrEqual(600, $targets->json('data.campaign.next.waiting_seconds'));

        // The server picks the agent itself: a campaign transfer cannot also name an extension or a number.
        $this->postJson($this->url('transfer'), ['campaign' => true, 'extension' => '1002'])->assertUnprocessable();
        $this->postJson($this->url('transfer'), ['campaign' => true, 'number' => '5550102030'])->assertUnprocessable();
        $this->postJson($this->url('transfer'), ['campaign' => false])->assertUnprocessable();

        $this->postJson($this->url('warm-transfer'), ['campaign' => true])->assertOk()->assertJsonPath('data.extension', '1003');
        self::assertSame('warm-start', $this->sent[0][0]);
        self::assertSame('1003', $this->sent[0][1]['extension']);
        $this->postJson($this->url('warm-transfer/cancel'))->assertOk();

        $this->postJson($this->url('transfer'), ['campaign' => true])->assertOk()->assertJsonPath('data.extension', '1003');
        self::assertSame(['transfer', '1003'], [$this->sent[2][0], $this->sent[2][1]['extension']]);
        self::assertTrue(json_decode((string) DB::table('call_control_actions')->where('organization_id', $this->org->id)->where('operation', 'transfer')->value('parameters'), true)['campaign']);

        // 1003 takes another call: the next transfer goes to 1002. With nobody free, nothing is sent.
        DB::table('organization_memberships')->where('organization_id', $this->org->id)->where('user_id', $people['1003'])->update(['agent_call_state' => 'connected', 'agent_call_seen_at' => now()]);
        $this->getJson($this->url('transfer-targets'))->assertOk()->assertJsonPath('data.campaign.free', 1)->assertJsonPath('data.campaign.next.number', '1002');
        $ready('1002', 2, true);
        $this->getJson($this->url('transfer-targets'))->assertOk()->assertJsonPath('data.campaign.free', 0)->assertJsonPath('data.campaign.next', null);
        $sent = count($this->sent);
        $this->postJson($this->url('transfer'), ['campaign' => true])->assertUnprocessable();
        self::assertCount($sent, $this->sent);
    }

    /** @return \ArrayObject<int, string> the channels the tracker hung up */
    private function watchConferenceHangups(): \ArrayObject
    {
        $hung = new \ArrayObject();
        $this->app->instance(\App\Modules\CallControl\ConferenceHangup::class, new class($hung) extends \App\Modules\CallControl\ConferenceHangup {
            public function __construct(private \ArrayObject $hung) {}

            public function channels(array $channels): void
            {
                foreach ($channels as $channel) {
                    $this->hung->append($channel);
                }
            }
        });

        return $hung;
    }

    private function join(string $room, string ...$channels): void
    {
        foreach ($channels as $channel) {
            $this->event(['Event' => 'ConfbridgeJoin', 'Conference' => $room, 'Channel' => $channel]);
        }
    }

    /** A channel that really hangs up leaves its room and then a Hangup event follows. */
    private function hangsUp(string $room, string $channel): void
    {
        $this->event(['Event' => 'ConfbridgeLeave', 'Conference' => $room, 'Channel' => $channel]);
        $this->event(['Event' => 'Hangup', 'Channel' => $channel]);
    }

    public function test_when_the_customer_hangs_up_everyone_left_in_the_transfer_conference_is_hung_up(): void
    {
        $hung = $this->watchConferenceHangups();
        $room = 'c-0123456789';
        $this->join($room, 'PJSIP/1001-0000000a', 'PJSIP/1002-0000000c', 'PJSIP/connectivo-0000000b');
        // The agent leaving (the transfer completes) leaves the other two talking.
        $this->hangsUp($room, 'PJSIP/1001-0000000a');
        self::assertSame([], $hung->getArrayCopy());
        // The customer hangs up: the person transferred to is hung up too.
        $this->hangsUp($room, 'PJSIP/connectivo-0000000b');
        self::assertSame(['PJSIP/1002-0000000c'], $hung->getArrayCopy());

        // The customer waiting alone in the waiting room is not a transfer conference.
        $this->join('w-0123456789', 'PJSIP/connectivo-0000000d', 'PJSIP/1003-0000000e');
        $this->event(['Event' => 'ConfbridgeLeave', 'Conference' => 'w-0123456789', 'Channel' => 'PJSIP/connectivo-0000000d']);
        self::assertSame(['PJSIP/1002-0000000c'], $hung->getArrayCopy());

        // The customer hangs up while waiting on hold during a consult: the agent and the consulted person are hung up.
        $hung->exchangeArray([]);
        $this->join('c-aaaaaaaaaa', 'PJSIP/1001-00000011', 'PJSIP/1002-00000012');
        $this->join('w-aaaaaaaaaa', 'PJSIP/connectivo-00000013');
        $this->event(['Event' => 'ConfbridgeLeave', 'Conference' => 'w-aaaaaaaaaa', 'Channel' => 'PJSIP/connectivo-00000013']);
        $this->event(['Event' => 'Hangup', 'Channel' => 'PJSIP/connectivo-00000013']);
        self::assertSame(['PJSIP/1001-00000011', 'PJSIP/1002-00000012'], $hung->getArrayCopy());
    }

    public function test_when_the_person_transferred_to_hangs_up_the_customer_left_alone_is_hung_up_too(): void
    {
        $hung = $this->watchConferenceHangups();
        $room = 'c-cccccccccc';
        $this->join($room, 'PJSIP/1001-0000000a', 'PJSIP/1002-0000000c', 'PJSIP/connectivo-0000000b');
        // 3-way: the agent leaves; the customer and the person transferred to keep talking.
        $this->hangsUp($room, 'PJSIP/1001-0000000a');
        self::assertSame([], $hung->getArrayCopy());
        // The person transferred to hangs up: the customer is alone in the room and is hung up.
        $this->hangsUp($room, 'PJSIP/1002-0000000c');
        self::assertSame(['PJSIP/connectivo-0000000b'], $hung->getArrayCopy());

        // The consulted person leaves during the consult: the agent and the customer are still together, nobody is hung up.
        $hung->exchangeArray([]);
        $this->join('c-dddddddddd', 'PJSIP/1001-00000021', 'PJSIP/1002-00000022', 'PJSIP/connectivo-00000023');
        $this->hangsUp('c-dddddddddd', 'PJSIP/1002-00000022');
        self::assertSame([], $hung->getArrayCopy());
        // Then the agent ends the call: the customer is hung up rather than left waiting in the room.
        $this->hangsUp('c-dddddddddd', 'PJSIP/1001-00000021');
        self::assertSame(['PJSIP/connectivo-00000023'], $hung->getArrayCopy());

        // An outside number consulted through the carrier is a carrier leg too: when the agent leaves at 3-way, both stay.
        $hung->exchangeArray([]);
        $this->join('c-eeeeeeeeee', 'PJSIP/1001-00000031', 'PJSIP/connectivo-00000032', 'PJSIP/connectivo-00000033');
        $this->hangsUp('c-eeeeeeeeee', 'PJSIP/1001-00000031');
        self::assertSame([], $hung->getArrayCopy());
    }

    public function test_moving_the_agent_and_the_customer_into_a_new_consult_room_hangs_nobody_up(): void
    {
        $hung = $this->watchConferenceHangups();
        $agent = 'PJSIP/1001-0000000a';
        $customer = 'PJSIP/connectivo-0000000b';
        // First consult: the agent and the customer enter room A, the consulted person joins, then the consult is cancelled.
        $this->join('c-aaaaaaaaaa', $agent, $customer, 'PJSIP/1002-0000000c');
        $this->hangsUp('c-aaaaaaaaaa', 'PJSIP/1002-0000000c');
        self::assertSame([], $hung->getArrayCopy(), 'cancelling the consult leaves the agent and the customer together');
        // Second consult: warm-start moves both of them out of room A into room B. Leaving is not hanging up.
        $this->event(['Event' => 'ConfbridgeLeave', 'Conference' => 'c-aaaaaaaaaa', 'Channel' => $agent]);
        $this->event(['Event' => 'ConfbridgeLeave', 'Conference' => 'c-aaaaaaaaaa', 'Channel' => $customer]);
        $this->join('c-bbbbbbbbbb', $agent, $customer, 'PJSIP/1003-0000000d');
        self::assertSame([], $hung->getArrayCopy(), 'a move to another room must not hang up either side');
        // The second consult is cancelled too: still nobody is hung up, and the customer stays with the agent.
        $this->hangsUp('c-bbbbbbbbbb', 'PJSIP/1003-0000000d');
        self::assertSame([], $hung->getArrayCopy());
        // The agent really ends the call at last: now the customer is hung up.
        $this->hangsUp('c-bbbbbbbbbb', $agent);
        self::assertSame([$customer], $hung->getArrayCopy());
    }

    public function test_cancelling_a_consult_that_is_still_ringing_ends_the_ringing_and_a_3_way_waits_for_the_consulted_person(): void
    {
        $this->connect();
        $this->postJson($this->url('warm-transfer'), ['extension' => '1002'])->assertOk();
        // Nobody has picked up yet: a 3-way would leave the customer alone, so it is refused.
        $this->postJson($this->url('warm-transfer/merge'))->assertStatus(409);
        self::assertCount(1, $this->sent, 'the refused 3-way sent nothing to the call server');
        // Cancelling now must stop the ringing of 1002 (and never touch the customer or the agent).
        $this->postJson($this->url('warm-transfer/cancel'))->assertOk()->assertJsonPath('data.state', 'none');
        [$operation, $input] = $this->sent[1];
        self::assertSame('warm-cancel', $operation);
        self::assertSame('', $input['consult_channel']);
        self::assertSame('PJSIP/1002-', $input['consult_prefix']);
        // The next consult starts cleanly.
        $this->postJson($this->url('warm-transfer'), ['extension' => '1002'])->assertOk();
    }

    public function test_warm_transfer_needs_a_connected_call_and_a_known_extension(): void
    {
        $this->postJson($this->url('warm-transfer'), ['extension' => '1002'])->assertOk()->assertJsonPath('data.mode', 'simulation')->assertJsonPath('data.dispatched', false);
        self::assertCount(0, $this->sent);
        $this->postJson($this->url('warm-transfer/merge'))->assertStatus(409);
        $this->connect();
        $this->postJson($this->url('warm-transfer'), ['extension' => '9999'])->assertUnprocessable();
        $this->postJson($this->url('warm-transfer'), ['extension' => '1001'])->assertUnprocessable();
        $this->postJson($this->url('warm-transfer'), ['extension' => '1002', 'extra' => 1])->assertUnprocessable();
        $this->postJson($this->url('warm-transfer/merge'))->assertStatus(409);
    }

    public function test_the_queue_is_offered_and_a_call_can_be_moved_into_it(): void
    {
        $queue = 'org'.$this->org->id.'support';
        $this->getJson($this->url('transfer-targets'))->assertOk()->assertJsonPath('data.queues.0.id', $queue);
        $this->connect();
        $this->postJson($this->url('queue-transfer'), ['queue' => 'org99999support'])->assertUnprocessable();
        $this->postJson($this->url('queue-transfer'), ['queue' => 'x; Hangup'])->assertUnprocessable();
        $this->postJson($this->url('queue-transfer'), ['queue' => $queue])->assertOk()->assertJsonPath('data.dispatched', true);
        self::assertSame(['queue-transfer', ['queue' => $queue, 'channel' => 'PJSIP/connectivo-0000000b']], $this->sent[0]);
    }

    public function test_an_outbound_call_can_be_sent_to_the_campaign_bot_set_to_outbound_call_transfer(): void
    {
        $campaign = $this->postJson('/api/v1/organizations/'.$this->org->id.'/campaigns', ['code' => 'T'.Str::upper(Str::random(5)), 'name' => 'Transfer', 'kind' => 'outreach'])->assertCreated()->json('data.id');
        DB::table('campaign_assignments')->insert(['organization_id' => $this->org->id, 'user_id' => $this->user->id, 'campaign_id' => $campaign, 'created_at' => now()]);
        $this->getJson($this->url('transfer-targets'))->assertOk()->assertJsonPath('data.bot', null);
        $this->connect();
        $this->postJson($this->url('bot-transfer'))->assertUnprocessable();
        // An auto dial bot is not offered for transfers; only a bot in "outbound call transfer" mode is.
        $bot = DB::table('voice_bots')->insertGetId(['organization_id' => $this->org->id, 'name' => 'Closer bot', 'ip' => '65.108.15.117', 'did' => '77777', 'campaign_id' => $campaign, 'active' => true, 'mode' => 'auto_dial', 'created_at' => now(), 'updated_at' => now()]);
        $this->getJson($this->url('transfer-targets'))->assertOk()->assertJsonPath('data.bot', null);
        DB::table('voice_bots')->where('id', $bot)->update(['mode' => 'outbound_transfer']);
        $this->getJson($this->url('transfer-targets'))->assertOk()->assertJsonPath('data.bot.name', 'Closer bot');
        $this->postJson($this->url('bot-transfer'))->assertOk()->assertJsonPath('data.dispatched', true)->assertJsonPath('data.bot', 'Closer bot');
        self::assertSame(['bot-transfer', ['bot_did' => '77777', 'bot_endpoint' => 'trk-65-108-15-117', 'channel' => 'PJSIP/connectivo-0000000b']], $this->sent[0]);
        // The dialer does not send its answered calls to a transfer bot.
        self::assertNull(\App\Modules\Voice\VoiceBots::forCampaign($this->org->id, $campaign));
    }

    public function test_the_recording_can_be_paused_and_resumed_on_the_customer_leg(): void
    {
        $this->postJson($this->url('recording'), ['action' => 'pause'])->assertOk()->assertJsonPath('data.recording', 'unavailable');
        self::assertCount(0, $this->sent);
        $this->connect();
        $this->postJson($this->url('recording'), ['action' => 'pause'])->assertOk()->assertJsonPath('data.recording', 'paused');
        $this->postJson($this->url('recording'), ['action' => 'resume'])->assertOk()->assertJsonPath('data.recording', 'recording');
        self::assertSame(['recording', ['state' => 'pause', 'channel' => 'PJSIP/connectivo-0000000b']], $this->sent[0]);
        self::assertSame('resume', $this->sent[1][1]['state']);
        $this->postJson($this->url('recording'), ['action' => 'erase'])->assertUnprocessable();
    }

    public function test_a_connected_call_is_listed_as_a_recording_and_the_real_file_is_served(): void
    {
        $directory = sys_get_temp_dir().'/rec'.Str::random(6);
        mkdir($directory);
        config(['dialer.recordings.directory' => $directory]);
        $this->connect();
        $row = DB::table('recording_metadata')->where('organization_id', $this->org->id)->first();
        self::assertSame('file:rec-1796754745.12.wav', $row->storage_ref);
        $this->getJson($this->url('live'))->assertOk()->assertJsonPath('data.recording', true);
        $this->event(['Event' => 'DialEnd', 'Channel' => 'PJSIP/1001-0000000a', 'DestChannel' => 'PJSIP/connectivo-0000000b', 'DialStatus' => 'ANSWER']);
        self::assertSame(1, DB::table('recording_metadata')->where('organization_id', $this->org->id)->count(), 'one recording per call');

        $serve = fn () => (new \ReflectionMethod(MediaController::class, 'recording'))->invoke($this->app->make(MediaController::class), $row);
        try {
            $serve();
            self::fail('a missing file must not be served');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            self::assertSame(404, $e->getStatusCode());
        }
        file_put_contents($directory.'/rec-1796754745.12.wav', 'RIFFreal');
        $response = $serve();
        self::assertInstanceOf(\Symfony\Component\HttpFoundation\BinaryFileResponse::class, $response);
        self::assertSame('audio/wav', $response->headers->get('Content-Type'));
        unlink($directory.'/rec-1796754745.12.wav');
        rmdir($directory);
    }

    public function test_nothing_is_listed_as_recorded_while_recording_is_not_configured(): void
    {
        config(['dialer.recordings.directory' => '']);
        $this->connect();
        self::assertSame(0, DB::table('recording_metadata')->where('organization_id', $this->org->id)->count());
    }

    public function test_the_extension_list_generates_the_queue_and_records_inbound_calls(): void
    {
        $queues = tempnam(sys_get_temp_dir(), 'q');
        $routes = tempnam(sys_get_temp_dir(), 'r');
        $endpoints = tempnam(sys_get_temp_dir(), 'e');
        config(['dialer.softphone.secret' => 'synthetic-secret', 'dialer.softphone.endpoints_file' => $endpoints, 'dialer.softphone.did_routes_file' => $routes,
            'dialer.softphone.queues_file' => $queues, 'dialer.recordings.directory' => '/var/spool/asterisk/monitor']);
        $this->app->make(ExtensionRouting::class)->sync();
        $queue = (string) file_get_contents($queues);
        self::assertStringContainsString('[org'.$this->org->id.'support]', $queue);
        self::assertStringContainsString('ringinuse=no', $queue);
        // Extension 1001 is the super administrator's line: super admins never get queue calls.
        // Extension 1001 is the super administrator's line: super admins never get queue calls.
        self::assertStringNotContainsString('member => PJSIP/1001', $queue);
        self::assertStringContainsString('member => PJSIP/1002', $queue);
        [, $inQueue] = explode('[org'.$this->org->id.'in]', $queue);
        self::assertStringNotContainsString('member =>', $inQueue, 'calls from outside wait in a queue that rings nobody');
        $inbound = (string) file_get_contents($routes);
        self::assertStringContainsString('MixMonitor(/var/spool/asterisk/monitor/rec-${CHANNEL(linkedid)}.wav)', $inbound);
        self::assertStringContainsString('Dial(PJSIP/1001,40)', $inbound, 'the super administrator line still rings directly');
        array_map('unlink', [$queues, $routes, $endpoints]);
    }

    private function denyByCampaign(array $options): void
    {
        // Super administrators are never restricted by campaigns, so act as an ordinary agent.
        DB::table('users')->where('id', $this->user->id)->update(['platform_role' => 'agent']);
        $this->user->refresh();
        $this->app['auth']->forgetGuards();
        $this->actingAs($this->user, 'web')->withSession(['identity.version' => $this->user->session_version, 'identity.expires_at' => now()->addHour()->timestamp]);
        $id = DB::table('campaigns')->insertGetId(['organization_id' => $this->org->id, 'code' => 'P'.random_int(100, 999999), 'name' => 'Policy', 'kind' => 'outreach',
            'current_version' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $version = DB::table('campaign_configuration_versions')->insertGetId(['registry_id' => $id, 'version' => 1, 'base_version' => 0, 'desired_state' => 'active',
            'rollback_plan' => 'none', 'review_state' => 'published', 'author_id' => $this->user->id, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('campaign_version_options')->insert(['version_id' => $version, 'options' => json_encode((object) $options)]);
        DB::table('campaign_assignments')->insert(['organization_id' => $this->org->id, 'user_id' => $this->user->id, 'campaign_id' => $id, 'created_at' => now()]);
    }

    public function test_campaign_permit_options_remove_three_way_record_and_transfer(): void
    {
        $this->connect();
        $this->denyByCampaign(['permit_threeway' => 'Deny', 'permit_record' => 'Deny', 'permit_transfer' => 'Deny']);
        $this->postJson($this->url('warm-transfer'), ['extension' => '1002'])->assertForbidden();
        $this->postJson($this->url('warm-transfer/merge'))->assertForbidden();
        $this->postJson($this->url('recording'), ['action' => 'pause'])->assertForbidden();
        $this->postJson($this->url('queue-transfer'), ['queue' => 'org'.$this->org->id.'support'])->assertForbidden();
        $this->postJson($this->url('transfer'), ['extension' => '1002'])->assertForbidden();
        self::assertCount(0, $this->sent);
        $this->postJson($this->url('warm-transfer/cancel'))->assertStatus(409); // ending something is never blocked
    }

    public function test_group_restrictions_and_conference_aliases_use_the_same_keys(): void
    {
        $this->connect();
        $branch = DB::table('organization_branches')->insertGetId(['organization_id' => $this->org->id, 'name' => 'Main']);
        $team = DB::table('organization_teams')->insertGetId(['organization_id' => $this->org->id, 'branch_id' => $branch, 'name' => 'Restricted', 'dialer_restrictions' => json_encode(['record'])]);
        DB::table('organization_memberships')->where('organization_id', $this->org->id)->where('user_id', $this->user->id)->update(['team_id' => $team]);
        $this->postJson($this->url('recording'), ['action' => 'pause'])->assertForbidden();
        $this->postJson($this->url('warm-transfer'), ['extension' => '1002'])->assertOk();
        DB::table('organization_teams')->where('id', $team)->update(['dialer_restrictions' => '[]']);
        $this->denyByCampaign(['permit_conference' => 'Deny']);
        $this->postJson($this->url('warm-transfer/merge'))->assertForbidden();
        $this->postJson($this->url('recording'), ['action' => 'pause'])->assertOk();
    }
}
