<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Modules\CallControl\PhoneNumber;
use App\Modules\Foundation\Infrastructure\EnvironmentGuard;
use App\Modules\Provider\AsteriskCallProvider;
use App\Modules\Provider\AsteriskManager;
use App\Modules\Provider\MockCallProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class AsteriskCallProviderTest extends TestCase
{
    private string $log;
    /** @var resource|null */
    private $process = null;

    protected function setUp(): void
    {
        $this->log = tempnam(sys_get_temp_dir(), 'ami');
    }

    protected function tearDown(): void
    {
        if (is_resource($this->process)) {
            proc_terminate($this->process);
            proc_close($this->process);
        }
        @unlink($this->log);
    }

    private function server(): int
    {
        $pipes = [];
        $this->process = proc_open([PHP_BINARY, dirname(__DIR__).'/Fixtures/fake-ami.php', $this->log], [1 => ['pipe', 'w'], 2 => ['file', 'NUL' === PHP_OS ? 'NUL' : (PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null'), 'w']], $pipes, null, null, ['bypass_shell' => true]);
        self::assertIsResource($this->process);

        return (int) trim((string) fgets($pipes[1]));
    }

    public function test_numbers_are_normalized_to_digits_with_the_leading_one(): void
    {
        self::assertSame('15551234567', PhoneNumber::digits('+1 (555) 123-4567'));
        self::assertSame('15551234567', PhoneNumber::digits('5551234567'));
        self::assertSame('442071234567', PhoneNumber::digits('+44 20 7123 4567'));
    }

    public function test_a_direct_consult_leg_is_marked_auto_dial_so_the_softphone_answers_by_itself(): void
    {
        foreach (['DIRECT' => 'CallerID: AutoDial <1001>', 'RINGING' => 'CallerID: Warm transfer <1001>'] as $connect => $expected) {
            $port = $this->server();
            $provider = new AsteriskCallProvider(new AsteriskManager('127.0.0.1', $port, 'dialer', 'a-long-lab-secret'), new MockCallProvider(), 'dialer-out');
            $result = $provider->perform(7, 'warm-start', ['channel' => 'PJSIP/carrier-0000000b', 'agent_channel' => 'PJSIP/1001-0000000a', 'room' => 'c-0123456789', 'extension' => '1002', 'from' => '1001', 'connect' => $connect]);
            self::assertTrue($result['dispatched']);
            usleep(200000);
            $sent = (string) file_get_contents($this->log);
            self::assertStringContainsString($expected, $sent);
            self::assertStringContainsString('ExtraExten: c-0123456789', $sent, 'the customer joins the consult room at once: no hold room, no music');
            self::assertStringNotContainsString('w-0123456789', $sent);
            self::assertStringNotContainsString($connect === 'DIRECT' ? 'Warm transfer <' : 'AutoDial <', $sent);
            proc_terminate($this->process);
            proc_close($this->process);
            $this->process = null;
            file_put_contents($this->log, '');
        }
    }

    public function test_merging_leaves_the_customer_in_the_consult_room_and_cancelling_only_hangs_up_the_consulted_person(): void
    {
        $port = $this->server();
        $provider = new AsteriskCallProvider(new AsteriskManager('127.0.0.1', $port, 'dialer', 'a-long-lab-secret'), new MockCallProvider(), 'dialer-out');
        self::assertTrue($provider->perform(7, 'warm-merge', ['channel' => 'PJSIP/carrier-0000000b', 'room' => 'c-0123456789'])['dispatched']);
        usleep(200000);
        self::assertStringNotContainsString('Action: Redirect', (string) file_get_contents($this->log), 'moving the customer into its own room ended its conference and dropped the call');
        self::assertTrue($provider->perform(7, 'warm-cancel', ['channel' => 'PJSIP/carrier-0000000b', 'room' => 'c-0123456789', 'consult_channel' => 'PJSIP/1002-0000000c'])['dispatched']);
        usleep(200000);
        $sent = (string) file_get_contents($this->log);
        self::assertStringContainsString('Action: Hangup|Channel: PJSIP/1002-0000000c', $sent);
        self::assertStringNotContainsString('Action: Redirect', $sent);
    }

    public function test_cancelling_a_ringing_consult_hangs_up_only_that_extensions_channel_and_never_a_trunk(): void
    {
        $port = $this->server();
        $provider = new AsteriskCallProvider(new AsteriskManager('127.0.0.1', $port, 'dialer', 'a-long-lab-secret'), new MockCallProvider(), 'dialer-out');
        $provider->perform(7, 'warm-cancel', ['channel' => 'PJSIP/carrier-0000000b', 'room' => 'c-0123456789', 'consult_channel' => '', 'consult_prefix' => 'PJSIP/1002-']);
        $provider->perform(7, 'warm-cancel', ['channel' => 'PJSIP/carrier-0000000b', 'room' => 'c-0123456789', 'consult_channel' => '', 'consult_prefix' => 'PJSIP/connectivo-']);
        usleep(200000);
        $sent = (string) file_get_contents($this->log);
        self::assertStringContainsString('Action: Hangup|Channel: /^PJSIP\\/1002-[0-9a-f]{8}$/|Cause: 16', $sent);
        self::assertSame(1, substr_count($sent, 'Action: Hangup'), 'a carrier trunk prefix is never turned into a hangup pattern');
    }

    public function test_conference_hangup_sends_a_hangup_for_each_valid_channel_only(): void
    {
        $port = $this->server();
        $hangup = new \App\Modules\CallControl\ConferenceHangup(new AsteriskManager('127.0.0.1', $port, 'dialer', 'a-long-lab-secret'));
        $hangup->channels(['PJSIP/1004-0000007e', 'not a channel', 'Local/1@ctx-0000007f;1']);
        usleep(200000);
        $sent = (string) file_get_contents($this->log);
        self::assertStringContainsString('Action: Hangup|Channel: PJSIP/1004-0000007e|Cause: 16', $sent);
        self::assertSame(1, substr_count($sent, 'Action: Hangup'));
        (new \App\Modules\CallControl\ConferenceHangup(null))->channels(['PJSIP/1004-0000007e']);
    }

    public function test_queue_hangup_drops_only_a_valid_channel(): void
    {
        $port = $this->server();
        $provider = new AsteriskCallProvider(new AsteriskManager('127.0.0.1', $port, 'dialer', 'a-long-lab-secret'), new MockCallProvider(), 'dialer-out');
        self::assertTrue($provider->supports('queue-hangup'));
        $result = $provider->perform(7, 'queue-hangup', ['channel' => 'PJSIP/trk-1-2-3-4-0000001a']);
        self::assertSame(['live', true], [$result['mode'], $result['dispatched']]);
        usleep(200000);
        self::assertStringContainsString('Action: Hangup|Channel: PJSIP/trk-1-2-3-4-0000001a|Cause: 16', (string) file_get_contents($this->log));
        $this->expectException(\RuntimeException::class);
        $provider->perform(7, 'queue-hangup', ['channel' => 'x; Hangup']);
    }

    public function test_click_to_call_rings_the_extension_first_and_hands_the_destination_to_the_dialplan(): void
    {
        $port = $this->server();
        $provider = new AsteriskCallProvider(new AsteriskManager('127.0.0.1', $port, 'dialer', 'a-long-lab-secret'), new MockCallProvider(), 'dialer-out');
        $result = $provider->perform(7, 'click-to-call', ['extension' => '1001', 'destination' => '+1 555 123 4567']);
        self::assertSame(['live', true], [$result['mode'], $result['dispatched']]);
        self::assertStringStartsWith('dialer-', $result['provider_ref']);
        usleep(200000);
        $sent = (string) file_get_contents($this->log);
        self::assertStringContainsString('Action: Login|Username: dialer|Secret: a-long-lab-secret', $sent);
        self::assertStringContainsString('Action: Originate|Channel: PJSIP/1001|Context: dialer-out|Exten: 15551234567|Priority: 1', $sent);
        self::assertStringContainsString('Action: Logoff', $sent);
    }

    public function test_a_manual_call_carries_only_the_caller_id_and_never_an_answering_machine_request(): void
    {
        $port = $this->server();
        $provider = new AsteriskCallProvider(new AsteriskManager('127.0.0.1', $port, 'dialer', 'a-long-lab-secret'), new MockCallProvider(), 'dialer-out');
        $provider->perform(7, 'click-to-call', ['extension' => '1001', 'destination' => '15551234567', 'caller_id' => '4425293660', 'amd' => true, 'amd_campaign' => 12]);
        usleep(200000);
        $log = (string) file_get_contents($this->log);
        self::assertStringContainsString('Variable: DIALER_CID=4425293660', $log);
        self::assertStringNotContainsString('AMD_ON', $log);
    }

    public function test_an_auto_dialed_call_carries_the_campaigns_drop_seconds_and_drop_action_and_nothing_unsafe(): void
    {
        $port = $this->server();
        $provider = new AsteriskCallProvider(new AsteriskManager('127.0.0.1', $port, 'dialer', 'a-long-lab-secret'), new MockCallProvider(), 'dialer-out');
        $call = ['destination' => '15551234567', 'caller_id' => '4425293660', 'queue' => 'org7a12'];
        $provider->perform(7, 'auto-dial', $call + ['drop_seconds' => 30, 'drop_action' => 'HANGUP']);
        $provider->perform(7, 'auto-dial', $call + ['drop_seconds' => 20, 'drop_action' => 'AUDIO', 'drop_audio' => '/var/lib/dialer-asterisk/sounds/safe-harbor-1a2b3c4d']);
        $provider->perform(7, 'auto-dial', $call + ['drop_seconds' => 15, 'drop_action' => 'IN_GROUP', 'drop_queue' => 'org7a40']);
        // Another workspace's queue, a path that climbs out or carries more variables, and seconds out of range are never sent.
        $provider->perform(7, 'auto-dial', $call + ['drop_seconds' => 10, 'drop_action' => 'IN_GROUP', 'drop_queue' => 'org8a40']);
        $provider->perform(7, 'auto-dial', $call + ['drop_seconds' => 11, 'drop_action' => 'AUDIO', 'drop_audio' => '/var/../etc/passwd']);
        $provider->perform(7, 'auto-dial', $call + ['drop_seconds' => 12, 'drop_action' => 'AUDIO', 'drop_audio' => '/tmp/a,AMD_ON=1']);
        $provider->perform(7, 'auto-dial', $call + ['drop_seconds' => 500, 'drop_action' => 'HANGUP']);
        usleep(300000);
        $log = (string) file_get_contents($this->log);
        self::assertStringContainsString('Variable: AUTO_DEST=15551234567,AUTO_QUEUE=org7a12,DROP_SECONDS=30,DROP_ACTION=HANGUP|', $log);
        self::assertStringContainsString(',DROP_SECONDS=20,DROP_ACTION=AUDIO,DROP_AUDIO=/var/lib/dialer-asterisk/sounds/safe-harbor-1a2b3c4d|', $log);
        self::assertStringContainsString(',DROP_SECONDS=15,DROP_ACTION=IN_GROUP,DROP_QUEUE=org7a40|', $log);
        self::assertStringContainsString(',DROP_SECONDS=10,DROP_ACTION=HANGUP|', $log);
        self::assertStringContainsString(',DROP_SECONDS=11,DROP_ACTION=HANGUP|', $log);
        self::assertStringContainsString(',DROP_SECONDS=12,DROP_ACTION=HANGUP|', $log);
        self::assertStringNotContainsString('org8a40', $log);
        self::assertStringNotContainsString('passwd', $log);
        self::assertStringNotContainsString('AMD_ON', $log);
        self::assertStringContainsString('Variable: AUTO_DEST=15551234567,AUTO_QUEUE=org7a12|', $log, 'seconds out of range: the dialplan keeps its own wait');
    }

    public function test_an_amd_call_carries_the_machine_action_and_nothing_unsafe(): void
    {
        $port = $this->server();
        $provider = new AsteriskCallProvider(new AsteriskManager('127.0.0.1', $port, 'dialer', 'a-long-lab-secret'), new MockCallProvider(), 'dialer-out');
        $call = ['destination' => '15551234567', 'caller_id' => '4425293660', 'queue' => 'org7a12', 'amd' => true];
        $provider->perform(7, 'auto-dial', $call + ['amd_action' => 'MESSAGE', 'amd_unknown' => 'INGROUP', 'amd_audio' => '/var/lib/dialer-asterisk/sounds/am-message-1a2b3c4d',
            'amd_wfs' => '2000^2^30', 'amd_queue' => 'org7a40']);
        // A bad path, another workspace's queue and a WaitForSilence that could carry more variables are left out.
        $provider->perform(7, 'auto-dial', $call + ['amd_action' => 'MESSAGE', 'amd_unknown' => 'INGROUP', 'amd_audio' => '/tmp/a,X=1', 'amd_queue' => 'org8a40', 'amd_wfs' => '2000,2,30']);
        // Without AMD nothing about machines is sent.
        $provider->perform(7, 'auto-dial', ['amd' => false, 'amd_action' => 'MESSAGE', 'amd_audio' => '/var/x'] + $call);
        usleep(300000);
        $log = (string) file_get_contents($this->log);
        self::assertStringContainsString('AUTO_QUEUE=org7a12,AMD_ON=1,AMD_ACTION=MESSAGE,AMD_UNKNOWN=INGROUP,AMD_AUDIO=/var/lib/dialer-asterisk/sounds/am-message-1a2b3c4d,AMD_WFS=2000^2^30,AMD_QUEUE=org7a40|', $log);
        self::assertStringContainsString('AUTO_QUEUE=org7a12,AMD_ON=1|', $log);
        self::assertStringNotContainsString('org8a40', $log);
        self::assertStringNotContainsString('X=1', $log);
        self::assertSame(2, substr_count($log, 'AMD_ON=1'));
    }

    public function test_an_in_group_transfer_sets_the_in_groups_drop_settings_then_moves_the_customer_and_pauses_stay_in_one_queue(): void
    {
        $port = $this->server();
        $provider = new AsteriskCallProvider(new AsteriskManager('127.0.0.1', $port, 'dialer', 'a-long-lab-secret'), new MockCallProvider(), 'dialer-out');
        $provider->perform(7, 'queue-transfer', ['channel' => 'PJSIP/connectivo-0000000b', 'queue' => 'org7i3', 'drop_seconds' => 360, 'drop_action' => 'IN_GROUP', 'drop_queue' => 'org7i4']);
        // Another workspace's drop queue falls back to hanging up.
        $provider->perform(7, 'queue-transfer', ['channel' => 'PJSIP/connectivo-0000000c', 'queue' => 'org7i3', 'drop_seconds' => 60, 'drop_action' => 'IN_GROUP', 'drop_queue' => 'org8i4']);
        try {
            $provider->perform(7, 'queue-transfer', ['channel' => 'PJSIP/connectivo-0000000d', 'queue' => 'org7i3']);
            self::fail('An in-group transfer without its drop seconds reached the call server.');
        } catch (RuntimeException) {
        }
        $provider->pauseInQueue(7, 'org7i3', '1002', false);
        $provider->pauseInQueue(7, 'org8i3', '1002', true);
        usleep(300000);
        $log = (string) file_get_contents($this->log);
        self::assertStringContainsString('Action: Setvar|Channel: PJSIP/connectivo-0000000b|Variable: DROP_SECONDS|Value: 360', $log);
        self::assertStringContainsString('Action: Setvar|Channel: PJSIP/connectivo-0000000b|Variable: DROP_ACTION|Value: IN_GROUP', $log);
        self::assertStringContainsString('Action: Setvar|Channel: PJSIP/connectivo-0000000b|Variable: DROP_QUEUE|Value: org7i4', $log);
        self::assertStringContainsString('Action: Redirect|Channel: PJSIP/connectivo-0000000b|Context: dialer-ingroup|Exten: org7i3|Priority: 1', $log);
        self::assertStringContainsString('Action: Setvar|Channel: PJSIP/connectivo-0000000c|Variable: DROP_ACTION|Value: HANGUP', $log);
        self::assertStringNotContainsString('org8i4', $log);
        self::assertStringNotContainsString('connectivo-0000000d', $log);
        self::assertStringContainsString('Action: QueuePause|Interface: PJSIP/1002|Queue: org7i3|Paused: false', $log);
        self::assertStringNotContainsString('org8i3', $log);
    }

    public function test_an_in_group_consult_rings_the_in_groups_queue_into_the_room_and_a_cancel_ends_only_that_consult(): void
    {
        $port = $this->server();
        $provider = new AsteriskCallProvider(new AsteriskManager('127.0.0.1', $port, 'dialer', 'a-long-lab-secret'), new MockCallProvider(), 'dialer-out');
        $provider->perform(7, 'warm-start', ['channel' => 'PJSIP/connectivo-0000000b', 'agent_channel' => 'PJSIP/1001-0000000a', 'room' => 'c-0a1b2c3d4e',
            'queue' => 'org7i3', 'wait_seconds' => 120, 'customer_number' => '14155550101', 'from' => '1001']);
        foreach ([['wait_seconds' => 5], ['wait_seconds' => 601], ['queue' => 'org7i3;X'], ['wait_seconds' => '120']] as $bad) {
            try {
                $provider->perform(7, 'warm-start', $bad + ['channel' => 'PJSIP/connectivo-0000000b', 'agent_channel' => 'PJSIP/1001-0000000a', 'room' => 'c-0a1b2c3d4e', 'queue' => 'org7i3', 'wait_seconds' => 120]);
                self::fail('An invalid in-group consult reached the call server.');
            } catch (RuntimeException) {
            }
        }
        $provider->perform(7, 'warm-cancel', ['channel' => 'PJSIP/connectivo-0000000b', 'room' => 'c-0a1b2c3d4e', 'consult_channel' => '', 'consult_prefix' => 'Local/org7i3-c-0a1b2c3d4e@dialer-ingroup-consult-']);
        $provider->perform(7, 'warm-cancel', ['channel' => 'PJSIP/connectivo-0000000b', 'room' => 'c-0a1b2c3d4e', 'consult_channel' => 'Local/org7i3-c-0a1b2c3d4e@dialer-ingroup-consult-0000001f;1']);
        $provider->perform(7, 'warm-cancel', ['channel' => 'PJSIP/connectivo-0000000b', 'room' => 'c-0a1b2c3d4e', 'consult_channel' => '', 'consult_prefix' => 'Local/org7i3@dialer-ingroup-consult-']);
        usleep(300000);
        $log = (string) file_get_contents($this->log);
        self::assertStringContainsString('Action: Redirect|Channel: PJSIP/1001-0000000a|Context: dialer-conf|Exten: c-0a1b2c3d4e|Priority: 1|ExtraChannel: PJSIP/connectivo-0000000b', $log);
        self::assertStringContainsString('Action: Originate|Channel: Local/org7i3-c-0a1b2c3d4e@dialer-ingroup-consult/n|Context: dialer-conf|Exten: c-0a1b2c3d4e|Priority: 1|CallerID: Customer <14155550101>|Timeout: 120000|Async: true', $log);
        self::assertStringContainsString('Action: Hangup|Channel: /^Local\\/org7i3-c-0a1b2c3d4e@dialer-ingroup-consult-[0-9a-f]{8};[12]$/|Cause: 16', $log);
        self::assertStringContainsString('Action: Hangup|Channel: Local/org7i3-c-0a1b2c3d4e@dialer-ingroup-consult-0000001f;1', $log);
        self::assertSame(1, substr_count($log, 'Action: Originate'));
        self::assertSame(2, substr_count($log, 'Action: Hangup'), 'a prefix without the room ends nothing');
    }

    public function test_a_member_penalty_is_set_only_in_this_workspaces_campaign_queue(): void
    {
        $port = $this->server();
        $provider = new AsteriskCallProvider(new AsteriskManager('127.0.0.1', $port, 'dialer', 'a-long-lab-secret'), new MockCallProvider(), 'dialer-out');
        $provider->memberPenalty(7, 'org7a12', '1001', 3);
        $provider->memberPenalty(7, 'org8a12', '1001', 4);
        $provider->memberPenalty(7, 'org7support', '1001', 5);
        $provider->memberPenalty(7, 'org7a12', '10x1', 6);
        $provider->memberPenalty(7, 'org7a12', '1001', -1);
        usleep(200000);
        $log = (string) file_get_contents($this->log);
        self::assertStringContainsString('Action: QueuePenalty|Interface: PJSIP/1001|Penalty: 3|Queue: org7a12', $log);
        self::assertSame(1, substr_count($log, 'QueuePenalty'));
    }

    public function test_an_outside_transfer_sends_the_customer_to_the_trunk_context_with_the_callers_id(): void
    {
        $port = $this->server();
        $provider = new AsteriskCallProvider(new AsteriskManager('127.0.0.1', $port, 'dialer', 'a-long-lab-secret'), new MockCallProvider(), 'dialer-out');
        $result = $provider->perform(7, 'transfer-out', ['channel' => 'PJSIP/connectivo-0000000b', 'destination' => '15550102030', 'caller_id' => '4425293660']);
        self::assertTrue($result['dispatched']);
        usleep(200000);
        $sent = (string) file_get_contents($this->log);
        self::assertStringContainsString('Action: Setvar|Channel: PJSIP/connectivo-0000000b|Variable: XFER_CID|Value: 4425293660', $sent);
        self::assertStringContainsString('Action: Redirect|Channel: PJSIP/connectivo-0000000b|Context: dialer-xfer-out|Exten: 15550102030|Priority: 1', $sent);

        foreach ([['destination' => '123'], ['destination' => '1555010203x'], ['caller_id' => '44x'], ['channel' => 'PJSIP/connectivo']] as $bad) {
            try {
                $provider->perform(7, 'transfer-out', $bad + ['channel' => 'PJSIP/connectivo-0000000b', 'destination' => '15550102030', 'caller_id' => '']);
                self::fail('An invalid outside transfer reached the call server.');
            } catch (RuntimeException) {
            }
        }
    }

    public function test_an_outside_consult_is_rung_through_the_trunk_into_the_consult_room(): void
    {
        $port = $this->server();
        $provider = new AsteriskCallProvider(new AsteriskManager('127.0.0.1', $port, 'dialer', 'a-long-lab-secret'), new MockCallProvider(), 'dialer-out');
        $provider->perform(7, 'warm-start', ['channel' => 'PJSIP/connectivo-0000000b', 'agent_channel' => 'PJSIP/1001-0000000a', 'room' => 'c-0123456789', 'destination' => '15550102030', 'caller_id' => '4425293660', 'from' => '1001']);
        usleep(200000);
        $sent = (string) file_get_contents($this->log);
        self::assertStringContainsString('Action: Originate|Channel: PJSIP/1125615550102030@connectivo|Context: dialer-conf|Exten: c-0123456789|Priority: 1|CallerID: <4425293660>', $sent);
        self::assertStringNotContainsString('Channel: PJSIP/1002', $sent);
    }

    public function test_the_extension_that_gets_a_transferred_call_sees_the_customers_number(): void
    {
        $port = $this->server();
        $provider = new AsteriskCallProvider(new AsteriskManager('127.0.0.1', $port, 'dialer', 'a-long-lab-secret'), new MockCallProvider(), 'dialer-out');
        $provider->perform(7, 'warm-start', ['channel' => 'PJSIP/carrier-0000000b', 'agent_channel' => 'PJSIP/1001-0000000a', 'room' => 'c-0123456789', 'extension' => '1002', 'from' => '1001', 'connect' => 'RINGING', 'customer_number' => '12092592594']);
        usleep(200000);
        self::assertStringContainsString('Channel: PJSIP/1002|Context: dialer-conf|Exten: c-0123456789|Priority: 1|CallerID: Customer <12092592594>', (string) file_get_contents($this->log));
        proc_terminate($this->process);
        proc_close($this->process);
        $this->process = null;
        file_put_contents($this->log, '');

        $port = $this->server();
        $provider = new AsteriskCallProvider(new AsteriskManager('127.0.0.1', $port, 'dialer', 'a-long-lab-secret'), new MockCallProvider(), 'dialer-out');
        $provider->perform(7, 'transfer', ['channel' => 'PJSIP/carrier-0000000b', 'extension' => '1002', 'customer_number' => '2092592594']);
        usleep(200000);
        $sent = (string) file_get_contents($this->log);
        self::assertStringContainsString('Action: Setvar|Channel: PJSIP/carrier-0000000b|Variable: CALLERID(num)|Value: 12092592594', $sent);
        self::assertStringContainsString('Action: Redirect|Channel: PJSIP/carrier-0000000b|Context: dialer-agent|Exten: 1002', $sent);
        self::assertLessThan(strpos($sent, 'Action: Redirect'), strpos($sent, 'Action: Setvar'));   // the number is set before the call moves
    }

    public function test_listening_rings_the_supervisor_and_spies_quietly_on_the_agents_channel_only(): void
    {
        $port = $this->server();
        $provider = new AsteriskCallProvider(new AsteriskManager('127.0.0.1', $port, 'dialer', 'a-long-lab-secret'), new MockCallProvider(), 'dialer-out');
        self::assertTrue($provider->supports('monitor'));
        $result = $provider->perform(7, 'monitor', ['channel' => 'PJSIP/1004-0000007e', 'endpoint' => '2001', 'agent_name' => 'Altaf <x>']);
        self::assertSame(['live', true], [$result['mode'], $result['dispatched']]);
        usleep(200000);
        $sent = (string) file_get_contents($this->log);
        self::assertStringContainsString('Action: Originate|Channel: PJSIP/2001|Application: ChanSpy|Data: PJSIP/1004-0000007e,qE|CallerID: Listening: Altaf x <0000>', $sent);
        $this->expectException(\RuntimeException::class);
        $provider->perform(7, 'monitor', ['channel' => 'Local/evil;1', 'endpoint' => '2001']);
    }

    public function test_other_operations_stay_simulations_and_never_open_a_connection(): void
    {
        $provider = new AsteriskCallProvider(new AsteriskManager('127.0.0.1', 1, 'dialer', 'a-long-lab-secret', 1), new MockCallProvider(), 'dialer-out');
        $result = $provider->perform(7, 'hangup', []);
        self::assertSame(['simulation', false], [$result['mode'], $result['dispatched']]);
        self::assertFalse($provider->supports('originate'));
    }

    public function test_a_refused_login_and_an_unreachable_server_fail_without_leaking_the_secret(): void
    {
        $port = $this->server();
        $bad = new AsteriskCallProvider(new AsteriskManager('127.0.0.1', $port, 'dialer', 'wrong'), new MockCallProvider(), 'dialer-out');
        try {
            $bad->perform(7, 'click-to-call', ['extension' => '1001', 'destination' => '15551234567']);
            self::fail('Expected a failure.');
        } catch (RuntimeException $error) {
            self::assertStringNotContainsString('wrong', $error->getMessage());
        }
        $down = new AsteriskCallProvider(new AsteriskManager('127.0.0.1', 1, 'dialer', 'a-long-lab-secret', 1), new MockCallProvider(), 'dialer-out');
        $this->expectException(RuntimeException::class);
        $down->perform(7, 'click-to-call', ['extension' => '1001', 'destination' => '15551234567']);
    }

    public function test_fields_cannot_inject_extra_manager_lines(): void
    {
        $port = $this->server();
        $provider = new AsteriskCallProvider(new AsteriskManager('127.0.0.1', $port, 'dialer', 'a-long-lab-secret'), new MockCallProvider(), 'dialer-out');
        $this->expectException(RuntimeException::class);
        $provider->perform(7, 'click-to-call', ['extension' => "1001\r\nAction: Command", 'destination' => '15551234567']);
    }
}
