<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Modules\CallControl\CallEventBroadcaster;
use App\Modules\CallControl\LiveCallTracker;
use App\Modules\Organizations\Organization;
use App\Modules\Provider\CallProvider;
use App\Modules\Workspace\ConfigurationRecord;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

final class DeadAirTest extends TestCase
{
    use DatabaseTransactions;

    private Organization $org;
    private string $linked;
    /** @var list<array{int, string, array<string, mixed>}> */
    private array $performed = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->org = Organization::create(['name' => (string) Str::uuid()]);
        DB::table('carrier_assets')->insert(['organization_id' => $this->org->id, 'code' => 'EP1001', 'kind' => 'endpoint', 'name' => 'Agent']);
        ConfigurationRecord::forceCreate(['organization_id' => $this->org->id, 'kind' => 'extension-profiles', 'name' => 'Agent', 'version' => 1,
            'fields' => ['softphone' => 'Yes', 'status' => 'Active', 'number' => '1001', 'asset_code' => 'EP1001']]);
        config(['dialer.dead_air_show_seconds' => 4, 'dialer.dead_air_hangup_seconds' => 6]);
        $this->linked = 'DA'.Str::random(8);
        Cache::forget('dead_air.heard');
    }

    private function tracker(): LiveCallTracker
    {
        $log = &$this->performed;
        $provider = new class($log) implements CallProvider {
            /** @param list<array{int, string, array<string, mixed>}> $log */
            public function __construct(private array &$log) {}

            public function supports(string $operation): bool
            {
                return true;
            }

            public function perform(int $organizationId, string $operation, array $parameters): array
            {
                $this->log[] = [$organizationId, $operation, $parameters];

                return ['mode' => 'mock', 'dispatched' => true, 'provider_ref' => 'x'];
            }
        };

        return new LiveCallTracker($this->app->make(CallEventBroadcaster::class), null, $provider);
    }

    /** A connected call: the agent's extension and the carrier channel both answered $seconds ago. */
    private function connectedCall(int $seconds): int
    {
        $this->tracker()->handle(['Event' => 'DialBegin', 'Channel' => 'PJSIP/1001-0000000a', 'DestChannel' => 'PJSIP/connectivo-0000000b', 'Exten' => '12092592594', 'Linkedid' => $this->linked]);
        $call = (int) DB::table('call_records')->where('correlation_id', $this->linked)->value('id');
        DB::table('call_legs')->where('call_id', $call)->update(['answered_at' => now()->subSeconds($seconds), 'state' => 'answered']);

        return $call;
    }

    /** @return array<string, string> */
    private function userEvent(string $name): array
    {
        return ['Event' => 'UserEvent', 'UserEvent' => $name, 'Channel' => 'PJSIP/connectivo-0000000b', 'Linkedid' => $this->linked];
    }

    private function heard(): void
    {
        $this->tracker()->handle(['Event' => 'ChannelTalkingStart', 'Channel' => 'PJSIP/connectivo-0000000b', 'Linkedid' => 'someone-else']);
    }

    public function test_a_connected_call_where_the_customer_says_nothing_turns_black_and_is_hung_up(): void
    {
        $tracker = $this->tracker();
        $call = $this->connectedCall(5);
        $tracker->handle($this->userEvent('DeadAirWatch'));
        $this->heard();

        $tracker->deadAirSweep();
        self::assertNotNull(DB::table('call_records')->where('id', $call)->value('dead_air_at'));
        self::assertSame([], $this->performed, 'Black after 10 seconds, but not hung up yet.');

        DB::table('call_legs')->where('call_id', $call)->update(['answered_at' => now()->subSeconds(8)]);
        $tracker->deadAirSweep();
        $tracker->deadAirSweep();
        self::assertCount(1, $this->performed, 'Hung up once, on the customer channel only.');
        self::assertSame([$this->org->id, 'queue-hangup', ['channel' => 'PJSIP/connectivo-0000000b']], $this->performed[0]);
    }

    public function test_a_customer_who_speaks_is_not_dead_air_and_the_mark_is_cleared(): void
    {
        $tracker = $this->tracker();
        $call = $this->connectedCall(5);
        $tracker->handle($this->userEvent('DeadAirWatch'));
        $this->heard();
        $tracker->deadAirSweep();
        self::assertNotNull(DB::table('call_records')->where('id', $call)->value('dead_air_at'));

        $tracker->handle(['Event' => 'ChannelTalkingStart', 'Channel' => 'PJSIP/connectivo-0000000b', 'Linkedid' => $this->linked]);
        $tracker->deadAirSweep();
        self::assertNull(DB::table('call_records')->where('id', $call)->value('dead_air_at'));
        self::assertSame([], $this->performed);

        // The agent's own channel talking says nothing about the customer.
        $other = 'DB'.Str::random(8);
        $this->linked = $other;
        $second = $this->connectedCall(5);
        $tracker->handle($this->userEvent('DeadAirWatch'));
        $tracker->handle(['Event' => 'ChannelTalkingStart', 'Channel' => 'PJSIP/1001-0000000a', 'Linkedid' => $other]);
        $tracker->deadAirSweep();
        self::assertNotNull(DB::table('call_records')->where('id', $second)->value('dead_air_at'));
    }

    public function test_calls_are_never_judged_without_the_dialplan_watch_or_without_any_talk_events(): void
    {
        $tracker = $this->tracker();
        $call = $this->connectedCall(60);
        $this->heard();
        $tracker->deadAirSweep();
        self::assertNull(DB::table('call_records')->where('id', $call)->value('dead_air_at'), 'No watch from the dialplan: not judged.');

        $tracker->handle($this->userEvent('DeadAirWatch'));
        Cache::forget('dead_air.heard');
        $tracker->deadAirSweep();
        self::assertNull(DB::table('call_records')->where('id', $call)->value('dead_air_at'), 'The call server never reported talking: nothing is hung up.');
        self::assertSame([], $this->performed);

        $this->heard();
        config(['dialer.dead_air_show_seconds' => 0]);
        $tracker->deadAirSweep();
        self::assertNull(DB::table('call_records')->where('id', $call)->value('dead_air_at'), 'Switched off.');
    }

    public function test_a_call_that_came_in_is_judged_from_the_moment_the_agent_answers(): void
    {
        $tracker = $this->tracker();
        // Inbound or queued: the carrier channel dials the agent. Only the agent's leg gets an answer time.
        $tracker->handle(['Event' => 'DialBegin', 'Channel' => 'PJSIP/connectivo-0000000b', 'DestChannel' => 'PJSIP/1001-0000000a', 'CallerIDNum' => '12092592594', 'Linkedid' => $this->linked]);
        $call = (int) DB::table('call_records')->where('correlation_id', $this->linked)->value('id');
        DB::table('call_legs')->where('call_id', $call)->where('leg_ref', 'PJSIP/connectivo-0000000b')->update(['started_at' => now()->subSeconds(90)]);
        $tracker->handle($this->userEvent('DeadAirWatch'));
        $this->heard();
        $tracker->deadAirSweep();
        self::assertNull(DB::table('call_records')->where('id', $call)->value('dead_air_at'), 'The agent has not answered yet: the customer is only waiting.');
        self::assertSame([], $this->performed);

        DB::table('call_legs')->where('call_id', $call)->where('leg_ref', 'PJSIP/1001-0000000a')->update(['answered_at' => now()->subSeconds(5)]);
        $tracker->deadAirSweep();
        self::assertNotNull(DB::table('call_records')->where('id', $call)->value('dead_air_at'));
    }

    public function test_a_call_the_agent_placed_is_judged_from_the_moment_the_customer_answers(): void
    {
        $tracker = $this->tracker();
        $tracker->handle(['Event' => 'DialBegin', 'Channel' => 'PJSIP/1001-0000000a', 'DestChannel' => 'PJSIP/connectivo-0000000b', 'Exten' => '12092592594', 'Linkedid' => $this->linked]);
        $call = (int) DB::table('call_records')->where('correlation_id', $this->linked)->value('id');
        $tracker->handle($this->userEvent('DeadAirWatch'));
        $this->heard();
        $tracker->deadAirSweep();
        self::assertNull(DB::table('call_records')->where('id', $call)->value('dead_air_at'), 'Still ringing at the customer.');

        DB::table('call_legs')->where('call_id', $call)->where('leg_ref', 'PJSIP/connectivo-0000000b')->update(['answered_at' => now()->subSeconds(5)]);
        $tracker->deadAirSweep();
        self::assertNotNull(DB::table('call_records')->where('id', $call)->value('dead_air_at'), 'The agent leg of an outbound call never gets an answer time.');
    }

    public function test_a_hello_before_the_agent_connected_means_the_call_is_never_dead_air(): void
    {
        $tracker = $this->tracker();
        $tracker->handle(['Event' => 'DialBegin', 'Channel' => 'PJSIP/1001-0000000a', 'DestChannel' => 'PJSIP/connectivo-0000000b', 'Exten' => '12092592594', 'Linkedid' => $this->linked]);
        $call = (int) DB::table('call_records')->where('correlation_id', $this->linked)->value('id');
        DB::table('call_legs')->where('call_id', $call)->where('leg_ref', 'PJSIP/connectivo-0000000b')->update(['answered_at' => now()->subSeconds(30)]);
        $tracker->handle($this->userEvent('DeadAirWatch'));
        $this->heard();
        $tracker->handle(['Event' => 'ChannelTalkingStart', 'Channel' => 'PJSIP/connectivo-0000000b', 'Linkedid' => $this->linked]);
        DB::table('call_legs')->where('call_id', $call)->where('leg_ref', 'PJSIP/1001-0000000a')->update(['answered_at' => now()->subSeconds(20)]);
        $tracker->deadAirSweep();
        self::assertNull(DB::table('call_records')->where('id', $call)->value('dead_air_at'));
        self::assertSame([], $this->performed);
    }
}
