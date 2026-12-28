<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Modules\Agents\ExtensionRouting;
use App\Modules\CallControl\LiveCallTracker;
use App\Modules\Identity\User;
use App\Modules\Organizations\Organization;
use App\Modules\Provider\CallProvider;
use App\Modules\Workspace\ConfigurationRecord;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

final class SoftphoneLiveTest extends TestCase
{
    use DatabaseTransactions;

    private Organization $org;
    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->org = Organization::create(['name' => (string) Str::uuid()]);
        $this->user = User::create(['name' => 'Synthetic', 'email' => Str::uuid().'@example.test', 'password' => Str::random(40), 'platform_role' => 'admin'])->refresh();
        $this->org->members()->attach($this->user, ['role' => 'owner']);
        $this->app['auth']->forgetGuards();
        $this->actingAs($this->user, 'web')->withSession(['identity.version' => $this->user->session_version, 'identity.expires_at' => now()->addHour()->timestamp]);
        $this->extension('1001', 'Mine', $this->user->id, '+1 (442) 529-3660');
        $this->extension('1002', 'Second agent', $this->signedInPerson());
        $this->extension('1003', 'Third agent', $this->signedInPerson());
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

    private function extension(string $number, string $name, ?int $user = null, string $callerId = ''): void
    {
        DB::table('carrier_assets')->insert(['organization_id' => $this->org->id, 'code' => 'EP'.$number, 'kind' => 'endpoint', 'name' => $name]);
        ConfigurationRecord::forceCreate(['organization_id' => $this->org->id, 'kind' => 'extension-profiles', 'name' => $name, 'version' => 1,
            'fields' => array_filter(['assigned_user_id' => $user, 'softphone' => 'Yes', 'status' => 'Active', 'number' => $number, 'asset_code' => 'EP'.$number, 'caller_id' => $callerId])]);
    }

    /** @param array<string, string> $event */
    private function event(array $event): void
    {
        $this->app->make(LiveCallTracker::class)->handle($event + ['Linkedid' => 'L1']);
    }

    public function test_dashboard_is_notified_only_after_the_call_observation_commits(): void
    {
        $organizations = [];
        $this->app['events']->listen('calls.observations.changed', function (int $organization) use (&$organizations): void {
            $organizations[] = $organization;
        });
        $observation = ['Event' => 'DialBegin', 'Channel' => 'PJSIP/1001-0000000a', 'DestChannel' => 'PJSIP/trunk-0000000b'];
        DB::beginTransaction();
        try {
            $this->event($observation);
            self::assertSame([], $organizations);
        } finally {
            DB::rollBack();
        }
        self::assertSame([], $organizations);
        DB::transaction(fn () => $this->event($observation));
        self::assertSame([$this->org->id], $organizations);
    }

    public function test_the_timer_state_follows_the_call_server_and_starts_only_when_the_customer_answers(): void
    {
        $this->getJson($this->url('live'))->assertOk()->assertJsonPath('data.state', 'none');

        $this->event(['Event' => 'DialBegin', 'Channel' => 'PJSIP/1001-0000000a', 'DestChannel' => 'PJSIP/connectivo-0000000b']);
        $this->getJson($this->url('live'))->assertOk()->assertJsonPath('data.state', 'ringing')->assertJsonPath('data.connected_seconds', null);

        $this->event(['Event' => 'DialEnd', 'Channel' => 'PJSIP/1001-0000000a', 'DestChannel' => 'PJSIP/connectivo-0000000b', 'DialStatus' => 'ANSWER']);
        $this->getJson($this->url('live'))->assertOk()->assertJsonPath('data.state', 'connected')->assertJsonPath('data.direction', 'outbound');

        $this->event(['Event' => 'Hangup', 'Channel' => 'PJSIP/connectivo-0000000b']);
        $this->event(['Event' => 'Hangup', 'Channel' => 'PJSIP/1001-0000000a']);
        $this->getJson($this->url('live'))->assertOk()->assertJsonPath('data.state', 'ended');
        // A call that began before this dial request is not this call.
        $this->getJson($this->url('live').'?since='.urlencode(now()->addMinute()->toIso8601String()))->assertOk()->assertJsonPath('data.state', 'none');
        $this->getJson($this->url('live').'?since=not-a-date')->assertUnprocessable();
    }

    public function test_an_unanswered_call_never_looks_connected(): void
    {
        $this->event(['Event' => 'DialBegin', 'Channel' => 'PJSIP/1001-0000000a', 'DestChannel' => 'PJSIP/connectivo-0000000b']);
        $this->event(['Event' => 'DialEnd', 'Channel' => 'PJSIP/1001-0000000a', 'DestChannel' => 'PJSIP/connectivo-0000000b', 'DialStatus' => 'BUSY']);
        $this->getJson($this->url('live'))->assertOk()->assertJsonPath('data.state', 'ringing');
        $this->event(['Event' => 'Hangup', 'Channel' => 'PJSIP/1001-0000000a']);
        $this->getJson($this->url('live'))->assertJsonPath('data.state', 'ended');
    }

    public function test_calls_of_other_extensions_and_unknown_channels_are_not_mine_and_not_recorded(): void
    {
        $this->event(['Event' => 'DialBegin', 'Channel' => 'PJSIP/1002-0000000c', 'DestChannel' => 'PJSIP/connectivo-0000000d', 'Linkedid' => 'L2']);
        $this->event(['Event' => 'DialBegin', 'Channel' => 'PJSIP/9999-0000000e', 'DestChannel' => 'PJSIP/connectivo-0000000f', 'Linkedid' => 'L3']);
        $this->event(['Event' => 'DialBegin', 'Channel' => 'Local/1@x-0001;1', 'DestChannel' => 'PJSIP/connectivo-00000010', 'Linkedid' => 'L4']);
        $this->getJson($this->url('live'))->assertOk()->assertJsonPath('data.state', 'none');
        self::assertSame(1, DB::table('call_records')->where('organization_id', $this->org->id)->count());
        self::assertSame(0, DB::table('call_records')->whereIn('correlation_id', ['L3', 'L4'])->count());
    }

    public function test_live_calls_report_shows_a_real_call_only_while_it_is_connected_or_dialing(): void
    {
        $this->event(['Event' => 'DialBegin', 'Channel' => 'PJSIP/connectivo-00000020', 'DestChannel' => 'PJSIP/1001-00000021', 'Linkedid' => 'L5']);
        $report = fn () => $this->getJson('/api/v1/organizations/'.$this->org->id.'/monitoring/report?source=workspace')->assertOk();
        $report()->assertJsonPath('data.calls.0.direction', 'inbound')->assertJsonPath('data.calls.0.state', 'Dialing');
        $this->event(['Event' => 'DialEnd', 'Channel' => 'PJSIP/connectivo-00000020', 'DestChannel' => 'PJSIP/1001-00000021', 'DialStatus' => 'ANSWER']);
        $report()->assertJsonPath('data.calls.0.state', 'Connected');
        $this->event(['Event' => 'Hangup', 'Channel' => 'PJSIP/connectivo-00000020']);
        $this->event(['Event' => 'Hangup', 'Channel' => 'PJSIP/1001-00000021']);
        $report()->assertJsonCount(0, 'data.calls');
    }

    public function test_transfer_targets_list_every_other_extension_of_the_workspace(): void
    {
        $this->getJson($this->url('transfer-targets'))->assertOk()->assertJsonCount(2, 'data.extensions')
            ->assertJsonPath('data.extensions.0.number', '1002')->assertJsonPath('data.extensions.1.number', '1003');
    }

    public function test_transfer_moves_only_the_customer_leg_to_a_known_extension(): void
    {
        $this->getJson($this->url('transfer-targets'))->assertOk();
        $this->postJson($this->url('transfer'), ['extension' => '9999'])->assertUnprocessable();
        $this->postJson($this->url('transfer'), ['extension' => '1001'])->assertUnprocessable();
        $this->postJson($this->url('transfer'), ['extension' => 'abc'])->assertUnprocessable();
        $this->postJson($this->url('transfer'), ['extension' => '1002', 'extra' => 1])->assertUnprocessable();

        $moved = new \ArrayObject();
        $this->app->bind(CallProvider::class, fn () => new class($moved) implements CallProvider {
            public function __construct(private \ArrayObject $moved) {}

            public function supports(string $operation): bool
            {
                return $operation === 'transfer';
            }

            public function perform(int $organizationId, string $operation, array $parameters): array
            {
                $this->moved->append($parameters);

                return ['mode' => 'live', 'dispatched' => true, 'provider_ref' => 'transfer-test'];
            }
        });
        // Not connected yet: nothing is moved, the answer is only a simulation.
        $this->postJson($this->url('transfer'), ['extension' => '1002'])->assertOk()->assertJsonPath('data.dispatched', false);
        self::assertSame([], $moved->getArrayCopy());

        $this->event(['Event' => 'DialBegin', 'Channel' => 'PJSIP/1001-0000000a', 'DestChannel' => 'PJSIP/connectivo-0000000b']);
        $this->event(['Event' => 'DialEnd', 'Channel' => 'PJSIP/1001-0000000a', 'DestChannel' => 'PJSIP/connectivo-0000000b', 'DialStatus' => 'ANSWER']);
        $this->postJson($this->url('transfer'), ['extension' => '1002'])->assertOk()->assertJsonPath('data.dispatched', true)->assertJsonPath('data.mode', 'live');
        self::assertSame([['extension' => '1002', 'channel' => 'PJSIP/connectivo-0000000b']], $moved->getArrayCopy());
        self::assertSame(2, DB::table('call_control_actions')->where('organization_id', $this->org->id)->where('operation', 'transfer')->count());
    }

    public function test_a_transfer_to_one_of_our_own_numbers_goes_straight_to_the_extension_it_rings(): void
    {
        $this->getJson($this->url('transfer-targets'))->assertOk();
        $line = ConfigurationRecord::where('organization_id', $this->org->id)->where('kind', 'extension-profiles')->where('fields->number', '1002')->firstOrFail();
        $mine = ConfigurationRecord::where('organization_id', $this->org->id)->where('kind', 'extension-profiles')->where('fields->number', '1001')->firstOrFail();
        foreach ([['did_19895753187', $line], ['did_12565550100', $mine]] as [$code, $target]) {
            $id = DB::table('inbound_destinations')->insertGetId(['organization_id' => $this->org->id, 'name' => $code, 'code' => $code, 'kind' => 'did', 'status' => 'approved']);
            ConfigurationRecord::forceCreate(['organization_id' => $this->org->id, 'kind' => 'did-preferences', 'name' => (string) $id, 'version' => 1,
                'fields' => ['active' => true, 'route_type' => 'extension', 'route_id' => $target->id]]);
        }
        $moved = new \ArrayObject();
        $this->app->bind(CallProvider::class, fn () => new class($moved) implements CallProvider {
            public function __construct(private \ArrayObject $moved) {}

            public function supports(string $operation): bool
            {
                return true;
            }

            public function perform(int $organizationId, string $operation, array $parameters): array
            {
                $this->moved->append([$operation, $parameters]);

                return ['mode' => 'live', 'dispatched' => true, 'provider_ref' => 'test'];
            }
        });
        $this->event(['Event' => 'DialBegin', 'Channel' => 'PJSIP/1001-0000000a', 'DestChannel' => 'PJSIP/connectivo-0000000b']);
        $this->event(['Event' => 'DialEnd', 'Channel' => 'PJSIP/1001-0000000a', 'DestChannel' => 'PJSIP/connectivo-0000000b', 'DialStatus' => 'ANSWER']);
        // Our own number that rings extension 1002 is an internal transfer: no trip through the carrier and back.
        $this->postJson($this->url('transfer'), ['number' => '(989) 575-3187'])->assertUnprocessable();   // formatted text is not a number the API accepts
        $this->postJson($this->url('transfer'), ['number' => '9895753187'])->assertOk()->assertJsonPath('data.dispatched', true)->assertJsonPath('data.extension', '1002');
        self::assertSame('transfer', $moved[0][0]);
        self::assertSame('1002', $moved[0][1]['extension']);
        self::assertArrayNotHasKey('destination', $moved[0][1]);
        // A number that rings the agent's own extension is refused.
        $this->postJson($this->url('transfer'), ['number' => '2565550100'])->assertUnprocessable();
        self::assertCount(1, $moved);
    }

    public function test_transfer_to_an_outside_number_sends_the_customer_out_through_the_trunk(): void
    {
        $this->event(['Event' => 'DialBegin', 'Channel' => 'PJSIP/1001-0000000a', 'DestChannel' => 'PJSIP/connectivo-0000000b']);
        $this->event(['Event' => 'DialEnd', 'Channel' => 'PJSIP/1001-0000000a', 'DestChannel' => 'PJSIP/connectivo-0000000b', 'DialStatus' => 'ANSWER']);
        $moved = new \ArrayObject();
        $this->app->bind(CallProvider::class, fn () => new class($moved) implements CallProvider {
            public function __construct(private \ArrayObject $moved) {}

            public function supports(string $operation): bool
            {
                return $operation === 'transfer-out';
            }

            public function perform(int $organizationId, string $operation, array $parameters): array
            {
                $this->moved->append([$operation, $parameters]);

                return ['mode' => 'live', 'dispatched' => true, 'provider_ref' => 'outside-test'];
            }
        });
        // Until the call server has the outside-transfer dialplan, the customer is never sent anywhere.
        $this->postJson($this->url('transfer'), ['number' => '5550102030'])->assertStatus(409);
        config(['dialer.outside_transfer_dialplan' => true]);
        foreach ([['number' => '12345'], ['number' => '555-010-2030'], ['extension' => '1002', 'number' => '5550102030'], ['number' => '5550102030', 'extra' => 1]] as $body) {
            $this->postJson($this->url('transfer'), $body)->assertUnprocessable();
        }
        DB::table('dnc_numbers')->insert(['organization_id' => $this->org->id, 'campaign_id' => null, 'phone' => '15550109999', 'added_by' => $this->user->id, 'created_at' => now()]);
        $this->postJson($this->url('transfer'), ['number' => '5550109999'])->assertUnprocessable()->assertJsonPath('error.details.number.0', 'This number cannot be contacted: suppressed.');
        self::assertSame([], $moved->getArrayCopy());

        $this->postJson($this->url('transfer'), ['number' => '+15550102030'])->assertOk()
            ->assertJsonPath('data.dispatched', true)->assertJsonPath('data.number', '15550102030');
        self::assertSame([['transfer-out', ['destination' => '15550102030', 'caller_id' => '4425293660', 'channel' => 'PJSIP/connectivo-0000000b']]], $moved->getArrayCopy());
        $logged = DB::table('call_control_actions')->where('organization_id', $this->org->id)->where('operation', 'transfer-out')->sole();
        self::assertSame('15550102030', json_decode((string) $logged->parameters, true)['number']);
    }

    public function test_a_failing_transfer_returns_a_clean_conflict(): void
    {
        $this->event(['Event' => 'DialBegin', 'Channel' => 'PJSIP/1001-0000000a', 'DestChannel' => 'PJSIP/connectivo-0000000b']);
        $this->event(['Event' => 'DialEnd', 'Channel' => 'PJSIP/1001-0000000a', 'DestChannel' => 'PJSIP/connectivo-0000000b', 'DialStatus' => 'ANSWER']);
        $this->app->bind(CallProvider::class, fn () => new class implements CallProvider {
            public function supports(string $operation): bool
            {
                return true;
            }

            public function perform(int $organizationId, string $operation, array $parameters): array
            {
                throw new \RuntimeException('secret detail');
            }
        });
        $this->postJson($this->url('transfer'), ['extension' => '1002'])->assertStatus(409)->assertDontSee('secret detail');
    }

    public function test_adding_an_extension_with_a_did_connects_it_to_the_trunk(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'did');
        $endpoints = tempnam(sys_get_temp_dir(), 'ep');
        config(['dialer.softphone.secret' => 'synthetic-webrtc-secret', 'dialer.softphone.endpoints_file' => $endpoints, 'dialer.softphone.did_routes_file' => $file]);
        $this->extension('1004', 'Added later', null, '(209) 259-2594');
        // Saving the profile ran the sync through the model event.
        $routes = (string) file_get_contents($file);
        self::assertStringContainsString("exten => 2092592594,1,NoOp", $routes);
        self::assertMatchesRegularExpression('/exten => 2092592594,1,NoOp.*\n(?: same => n,MixMonitor.*\n)? same => n,Dial\(PJSIP\/1004,40\)\n same => n,Answer\(\)\n same => n,Playback\(vm-nobodyavail/', $routes, 'a call rings its own agent first; with no campaign there is no other queue to fall back to');
        self::assertStringContainsString('exten => 4425293660,1,',$routes, 'an existing extension keeps its number');
        self::assertStringContainsString('Dial(PJSIP/1001,40)', $routes, 'a super administrator line rings directly');
        self::assertStringContainsString('exten => +12092592594,1,Goto(2092592594,1)', $routes);
        self::assertStringContainsString('[1004]', (string) file_get_contents($endpoints), 'the browser phone endpoint exists as well');
        self::assertStringNotContainsString('Dial(PJSIP/1002', $routes, 'an extension without a DID gets no inbound route');

        // Calling it again changes nothing.
        $before = $routes;
        $this->app->make(ExtensionRouting::class)->sync();
        self::assertSame($before, (string) file_get_contents($file));
        unlink($file);
        unlink($endpoints);
    }

    public function test_a_reserved_extension_still_gets_a_personal_browser_line(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'ep');
        $endpoints = new \App\Modules\Agents\WebRtcEndpoints('synthetic-webrtc-secret', $file, ['1002']);
        self::assertFalse($endpoints->supports('1002'), 'the desk phone endpoint stays reserved');
        self::assertFalse($endpoints->ensure('1002', '1002'));
        self::assertTrue($endpoints->supports('1002', 'sa-1-2-1002'));
        self::assertTrue($endpoints->ensure('1002', 'sa-1-2-1002'));
        self::assertFalse($endpoints->ensure('1002', 'sa-1-2-1003'), 'the endpoint name must belong to the extension');
        self::assertStringContainsString('[sa-1-2-1002]', (string) file_get_contents($file));
        unlink($file);
    }

    public function test_transfer_targets_show_who_is_available_and_offline_or_paused_colleagues_are_refused(): void
    {
        $offline = ConfigurationRecord::where('organization_id', $this->org->id)->where('fields->number', '1003')->firstOrFail();
        DB::table('sessions')->where('user_id', $offline->fields['assigned_user_id'])->delete();
        $rows = collect($this->getJson($this->url('transfer-targets'))->assertOk()->json('data.extensions'))->keyBy('number');
        self::assertSame('available', $rows['1002']['status']);
        self::assertTrue($rows['1002']['available']);
        self::assertSame('offline', $rows['1003']['status']);
        self::assertFalse($rows['1003']['available']);
        $this->postJson($this->url('transfer'), ['extension' => '1003'])->assertUnprocessable();
        $this->postJson($this->url('warm-transfer'), ['extension' => '1003'])->assertUnprocessable();
        $second = ConfigurationRecord::where('organization_id', $this->org->id)->where('fields->number', '1002')->firstOrFail();
        DB::table('organization_memberships')->where('organization_id', $this->org->id)->where('user_id', $second->fields['assigned_user_id'])->update(['agent_paused' => true]);
        self::assertSame('paused', collect($this->getJson($this->url('transfer-targets'))->json('data.extensions'))->firstWhere('number', '1002')['status']);
        $this->postJson($this->url('transfer'), ['extension' => '1002'])->assertUnprocessable();
    }

    public function test_an_outbound_call_keeps_the_number_the_agent_dialed_as_its_customer_number(): void
    {
        $this->event(['Event' => 'DialBegin', 'Channel' => 'PJSIP/1001-0000000a', 'DestChannel' => 'PJSIP/connectivo-0000000b', 'Exten' => '12092592594']);
        self::assertSame('12092592594', DB::table('call_records')->where('correlation_id', 'L1')->value('customer_number'));

        $this->event(['Event' => 'DialBegin', 'Channel' => 'PJSIP/1001-0000000c', 'DestChannel' => 'PJSIP/connectivo-0000000d', 'DialString' => '1125612092592595@connectivo', 'Linkedid' => 'L2']);
        self::assertSame('12092592595', DB::table('call_records')->where('correlation_id', 'L2')->value('customer_number'));

        // An internal extension is not a customer.
        $this->app->make(LiveCallTracker::class)->handle(['Event' => 'DialBegin', 'Channel' => 'PJSIP/1001-0000000e', 'DestChannel' => 'PJSIP/1002-0000000f', 'Exten' => '1002', 'Linkedid' => 'L3']);
        self::assertNull(DB::table('call_records')->where('correlation_id', 'L3')->value('customer_number'));
    }
}
