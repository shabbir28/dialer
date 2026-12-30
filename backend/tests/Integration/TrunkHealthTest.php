<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Modules\Carriers\SipOptionsProbe;
use App\Modules\Workspace\ConfigurationRecord;

final class TrunkHealthTest extends WorkspaceTestCase
{
    public function test_a_trunk_is_marked_not_reachable_for_calls_when_its_real_calls_fail(): void
    {
        [$user, $org] = $this->member('owner', 'admin');
        ConfigurationRecord::forceCreate(['organization_id' => $org->id, 'kind' => 'sip-profiles', 'name' => 'Carrier', 'version' => 1,
            'fields' => ['asset_code' => 'TRNK1', 'host' => '203.0.113.77', 'port' => 5060, 'transport' => 'UDP', 'status' => 'Active']]);
        ConfigurationRecord::forceCreate(['organization_id' => $org->id, 'kind' => 'extension-profiles', 'name' => 'Line 1002', 'version' => 1,
            'fields' => ['number' => '1002', 'status' => 'Active', 'softphone' => 'Yes']]);
        config(['dialer.carrier_trunk_host' => '203.0.113.77']);
        $this->app->instance(SipOptionsProbe::class, new class extends SipOptionsProbe {
            public function milliseconds(string $host, int $port): ?int
            {
                return 40;
            }
        });
        $tracker = app(\App\Modules\CallControl\LiveCallTracker::class);
        $this->asMember($user);
        $url = '/api/v1/organizations/'.$org->id.'/carrier-assets/health';
        $this->getJson($url)->assertOk()->assertJsonPath('data.trunks.0.outbound.state', 'unknown')->assertJsonPath('data.trunks.0.inbound.state', 'unknown');
        $this->travelTo(now()->startOfMinute());
        foreach ([1, 2] as $n) {
            $tracker->handle(['Event' => 'DialBegin', 'Channel' => 'PJSIP/1002-0000000'.$n, 'DestChannel' => 'PJSIP/connectivo-0000001'.$n, 'Linkedid' => 'out'.$n, 'Exten' => '1202555010'.$n]);
        }
        $this->travelTo(now()->addSeconds(12));
        $trunk = $this->getJson($url)->assertOk()->json('data.trunks.0');
        self::assertSame('failing', $trunk['outbound']['state']);
        self::assertStringContainsString('carrier side', $trunk['outbound']['reason']);
        self::assertSame('unknown', $trunk['inbound']['state']);
        self::assertTrue($trunk['reachable']);   // the SIP check answers, yet calls fail: the status says so
        $this->travelBack();
    }

    public function test_a_deleted_trunk_is_not_listed_in_the_health_table(): void
    {
        [$user, $org] = $this->member('owner', 'admin');
        foreach (['Kept' => '198.51.100.10', 'Removed' => '198.51.100.11'] as $name => $host) {
            ConfigurationRecord::forceCreate(['organization_id' => $org->id, 'kind' => 'sip-profiles', 'name' => $name, 'version' => 1,
                'fields' => ['asset_code' => 'T'.$name, 'host' => $host, 'port' => 5060, 'transport' => 'UDP', 'status' => 'ready']]);
        }
        $this->app->instance(SipOptionsProbe::class, new class extends SipOptionsProbe {
            public function milliseconds(string $host, int $port): ?int
            {
                return 40;
            }
        });
        $this->asMember($user);
        $url = '/api/v1/organizations/'.$org->id.'/carrier-assets/health';
        $this->getJson($url)->assertOk()->assertJsonCount(2, 'data.trunks');

        ConfigurationRecord::where('organization_id', $org->id)->where('name', 'Removed')->firstOrFail()->delete();
        $names = array_column($this->getJson($url)->assertOk()->assertJsonCount(1, 'data.trunks')->json('data.trunks'), 'name');
        self::assertSame(['Kept'], $names);
    }

    public function test_a_call_with_a_problem_is_listed_while_it_is_still_going(): void
    {
        [$user, $org] = $this->member('owner', 'admin');
        ConfigurationRecord::forceCreate(['organization_id' => $org->id, 'kind' => 'extension-profiles', 'name' => 'Line 1002', 'version' => 1,
            'fields' => ['number' => '1002', 'status' => 'Active', 'softphone' => 'Yes']]);
        $tracker = app(\App\Modules\CallControl\LiveCallTracker::class);
        $this->travelTo(now()->startOfMinute());
        $tracker->handle(['Event' => 'DialBegin', 'Channel' => 'PJSIP/1002-00000002', 'DestChannel' => 'PJSIP/carrier-00000003', 'Linkedid' => 'live1', 'Exten' => '12025550101']);
        $this->asMember($user);
        $url = '/api/v1/organizations/'.$org->id.'/carrier-assets/health';
        $this->getJson($url)->assertOk()->assertJsonCount(0, 'data.errors');   // only just dialed: nothing to report yet
        $this->travelTo(now()->addSeconds(12));
        $row = $this->getJson($url)->assertOk()->assertJsonCount(1, 'data.errors')->json('data.errors.0');
        self::assertTrue($row['live']);
        self::assertSame(['no ringing', 'carrier'], [$row['result'], $row['side']]);
        self::assertStringContainsString('In progress', $row['reason']);
        $tracker->handle(['Event' => 'DialState', 'DialStatus' => 'RINGING', 'Channel' => 'PJSIP/carrier-00000003', 'DestChannel' => 'PJSIP/carrier-00000003']);
        $this->getJson($url)->assertOk()->assertJsonCount(0, 'data.errors');   // ringing: the call is going normally
        $this->travelBack();
    }

    public function test_trunk_latency_and_call_errors_with_their_reason_are_listed_read_only_and_scoped_to_members(): void
    {
        [$user, $org] = $this->member('owner', 'admin');
        [$outsider, $other] = $this->member();
        foreach ([['Main trunk', 'TRNK1', '203.0.113.9'], ['Silent trunk', 'TRNK2', '203.0.113.10']] as [$name, $code, $host]) {
            ConfigurationRecord::forceCreate(['organization_id' => $org->id, 'kind' => 'sip-profiles', 'name' => $name, 'version' => 1,
                'fields' => ['asset_code' => $code, 'host' => $host, 'port' => 5060, 'transport' => 'UDP', 'status' => 'Active']]);
        }
        $this->app->instance(SipOptionsProbe::class, new class extends SipOptionsProbe {
            public function milliseconds(string $host, int $port): ?int
            {
                return $host === '203.0.113.9' ? 37 : null;
            }
        });
        foreach ([[$org->id, '1002'], [$org->id, '1003'], [$other->id, '2002']] as [$owner, $number]) {
            ConfigurationRecord::forceCreate(['organization_id' => $owner, 'kind' => 'extension-profiles', 'name' => 'Line '.$number, 'version' => 1,
                'fields' => ['number' => $number, 'status' => 'Active', 'softphone' => 'Yes']]);
        }
        // Calls as the call server reports them. Each scenario starts later than the one before it.
        $tracker = app(\App\Modules\CallControl\LiveCallTracker::class);
        $clock = now()->subHour()->startOfMinute();
        $at = function (int $seconds) use (&$clock): void { $this->travelTo($clock->copy()->addSeconds($seconds)); };
        $n = 0;
        $call = function (string $agent, string $peer, string $dialed, array $steps) use ($tracker, $at, &$clock, &$n): void {
            $n++;
            $clock = $clock->copy()->addMinutes(2);
            $from = 'PJSIP/'.$agent.'-'.sprintf('%08x', $n * 2);
            $to = 'PJSIP/'.$peer.'-'.sprintf('%08x', $n * 2 + 1);
            $at(0);
            $tracker->handle(['Event' => 'DialBegin', 'Channel' => $from, 'DestChannel' => $to, 'Linkedid' => 'link'.$n, 'Exten' => $dialed]);
            foreach ($steps as [$second, $event]) {
                $at($second);
                $tracker->handle($event + ['Channel' => $event['Event'] === 'HangupRequest' && ($event['Side'] ?? '') === 'agent' ? $from : $to, 'DestChannel' => $to]);
            }
            $at(end($steps)[0]);
            $tracker->handle(['Event' => 'Hangup', 'Channel' => $from, 'Cause' => '16']);
        };
        // A: the customer's phone rang and the agent gave up after 12 s.
        $call('1002', 'carrier', '12025550101', [[1, ['Event' => 'DialState', 'DialStatus' => 'RINGING']], [12, ['Event' => 'HangupRequest', 'Side' => 'agent']],
            [12, ['Event' => 'DialEnd', 'DialStatus' => 'CANCEL']], [12, ['Event' => 'Hangup', 'Cause' => '16', 'Cause-txt' => 'Normal Clearing']]]);
        // B: no ringing ever came back; the carrier timed out with "no answer" after 20 s.
        $call('1002', 'carrier', '12025550102', [[20, ['Event' => 'DialEnd', 'DialStatus' => 'NOANSWER']], [20, ['Event' => 'Hangup', 'Cause' => '19', 'Cause-txt' => 'User alerting, no answer']]]);
        // C: busy.
        $call('1002', 'carrier', '12025550103', [[3, ['Event' => 'DialEnd', 'DialStatus' => 'BUSY']], [3, ['Event' => 'Hangup', 'Cause' => '17', 'Cause-txt' => 'User busy']]]);
        // D: answered 2 s after it left, then 10 s of something: the carrier's announcement, not the customer.
        $call('1002', 'carrier', '12025550104', [[2, ['Event' => 'DialEnd', 'DialStatus' => 'ANSWER']], [12, ['Event' => 'HangupRequest']], [12, ['Event' => 'Hangup', 'Cause' => '16']]]);
        // E: a normal call: ringing, answered after 8 s, talked. Not an error.
        $call('1002', 'carrier', '12025550105', [[1, ['Event' => 'DialState', 'DialStatus' => 'RINGING']], [8, ['Event' => 'DialEnd', 'DialStatus' => 'ANSWER']], [60, ['Event' => 'Hangup', 'Cause' => '16']]]);
        // F: the carrier's network failed.
        $call('1002', 'carrier', '12025550106', [[1, ['Event' => 'DialEnd', 'DialStatus' => 'CONGESTION']], [1, ['Event' => 'Hangup', 'Cause' => '34', 'Cause-txt' => 'Circuit/channel congestion']]]);
        // G: extension to extension, and H: another workspace's call. Neither is an error here.
        $call('1002', '1003', '1003', [[5, ['Event' => 'DialEnd', 'DialStatus' => 'NOANSWER']], [5, ['Event' => 'Hangup', 'Cause' => '19']]]);
        $call('2002', 'carrier', '12025550108', [[5, ['Event' => 'DialEnd', 'DialStatus' => 'BUSY']], [5, ['Event' => 'Hangup', 'Cause' => '17']]]);
        $this->travelBack();

        $this->asMember($user);
        $url = '/api/v1/organizations/'.$org->id.'/carrier-assets/health';
        $data = $this->getJson($url)->assertOk()->assertHeader('Cache-Control', 'no-store, private')->json('data');
        self::assertSame([37, null], array_column($data['trunks'], 'latency_ms'));
        self::assertSame([true, false], array_column($data['trunks'], 'reachable'));
        $errors = $data['errors'];
        self::assertSame(['carrier failure', 'answered by carrier', 'busy', 'no ringing', 'cancelled'], array_column($errors, 'result'),
            'newest first; the normal call, the internal call and the other workspace are not listed');
        self::assertSame(['carrier', 'carrier', 'customer', 'carrier', 'agent'], array_column($errors, 'side'));
        self::assertSame('Q.850 34 · No circuit available · SIP 503', $errors[0]['cause']);
        self::assertStringContainsString('answered 2 s after', $errors[1]['reason']);
        self::assertSame('Q.850 17 · User busy · SIP 486', $errors[2]['cause']);
        self::assertStringContainsString('never reported ringing', $errors[3]['reason']);
        self::assertSame([false, 20], [$errors[3]['ringing'], $errors[3]['seconds']]);
        self::assertStringContainsString('while the customer\'s phone was ringing', $errors[4]['reason']);
        self::assertSame([true, 12], [$errors[4]['ringing'], $errors[4]['seconds']]);
        self::assertSame(['outbound'], array_values(array_unique(array_column($errors, 'direction'))));
        self::assertSame('carrier', $errors[0]['trunk']);
        self::assertArrayHasKey('ping_ms', $errors[0]);
        self::assertNull($errors[0]['ping_ms']);   // the trunk 'carrier' has no known address
        // The carrier trunk's address comes from config; a generated trunk names its own address.
        config(['dialer.carrier_trunk_host' => '203.0.113.9']);
        $host = new \ReflectionMethod(\App\Modules\Carriers\TrunkHealth::class, 'hostOf');
        $health = app(\App\Modules\Carriers\TrunkHealth::class);
        self::assertSame('203.0.113.9', $host->invoke($health, 'connectivo'));
        self::assertSame('66.135.28.68', $host->invoke($health, 'trk-66-135-28-68'));
        self::assertNull($host->invoke($health, 'other'));
        self::assertStringNotContainsString('12025550101', json_encode($data), 'numbers are masked');

        $this->asMember($outsider);
        $this->getJson($url)->assertNotFound();
    }

    public function test_the_live_trunk_ping_lists_every_trunk_and_never_probes_a_private_address(): void
    {
        [$user, $org] = $this->member('owner', 'admin');
        [$outsider] = $this->member();
        foreach ([['Private trunk', 'TRNK1', '10.0.0.5'], ['Named trunk', 'TRNK2', 'sip.carrier.example']] as [$name, $code, $host]) {
            ConfigurationRecord::forceCreate(['organization_id' => $org->id, 'kind' => 'sip-profiles', 'name' => $name, 'version' => 1,
                'fields' => ['asset_code' => $code, 'host' => $host, 'port' => 5060, 'transport' => 'UDP', 'status' => 'Active']]);
        }
        $this->asMember($user);
        $url = '/api/v1/organizations/'.$org->id.'/carrier-assets/ping';
        $this->getJson($url)->assertOk()->assertHeader('Cache-Control', 'no-store, private')->assertJsonCount(2, 'data.pings')
            ->assertJsonPath('data.pings.0.status', 'unsupported')->assertJsonPath('data.pings.1.status', 'unsupported')->assertJsonPath('data.pings.0.ms', null);
        $this->asMember($outsider);
        $this->getJson($url)->assertNotFound();
    }

    public function test_extension_presence_is_offline_until_the_owner_is_signed_in_and_hidden_from_outsiders(): void
    {
        [$user, $org] = $this->member('owner', 'admin');
        [$outsider] = $this->member();
        foreach (['1001', '1002'] as $number) {
            ConfigurationRecord::forceCreate(['organization_id' => $org->id, 'kind' => 'extension-profiles', 'name' => 'Line '.$number, 'version' => 1,
                'fields' => ['number' => $number, 'status' => 'Active', 'softphone' => 'Yes', 'asset_code' => 'EXT-'.$number, 'assigned_user_id' => $number === '1001' ? $user->id : null]]);
        }
        $this->asMember($user);
        $url = '/api/v1/organizations/'.$org->id.'/carrier-assets/extension-presence';
        $this->getJson($url)->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('data.extensions.1001', 'offline')->assertJsonPath('data.extensions.1002', 'offline');
        \Illuminate\Support\Facades\DB::table('sessions')->insert(['id' => 'presence-test', 'user_id' => $user->id, 'payload' => '', 'last_activity' => now()->timestamp]);
        $this->getJson($url)->assertOk()->assertJsonPath('data.extensions.1001', 'available')->assertJsonPath('data.extensions.1002', 'offline');
        $this->asMember($outsider);
        $this->getJson($url)->assertNotFound();
    }
}
