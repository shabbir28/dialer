<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Modules\Voice\BotPing;
use PHPUnit\Framework\TestCase;

final class BotPingTest extends TestCase
{
    public function test_a_sip_answer_gives_the_round_trip_and_silence_gives_null(): void
    {
        $probe = stream_socket_server('udp://127.0.0.1:0', $code, $message, STREAM_SERVER_BIND);
        $port = (int) substr(strrchr((string) stream_socket_get_name($probe, false), ':'), 1);
        fclose($probe);
        $silent = stream_socket_server('udp://127.0.0.2:0', $code, $message, STREAM_SERVER_BIND);
        if ($silent === false) {
            self::markTestSkipped('This host does not bind 127.0.0.2.');
        }
        $quiet = (int) substr(strrchr((string) stream_socket_get_name($silent, false), ':'), 1);
        $script = '$s = stream_socket_server("udp://127.0.0.1:'.$port.'", $c, $m, STREAM_SERVER_BIND); $r = stream_socket_recvfrom($s, 2048, 0, $peer); '
            .'if (str_starts_with($r, "OPTIONS sip:")) { stream_socket_sendto($s, "SIP/2.0 200 OK\r\n\r\n", 0, $peer); }';
        $server = proc_open([PHP_BINARY, '-r', $script], [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes);
        usleep(400000);
        $answered = BotPing::run(['up' => '127.0.0.1'], $port, 1.5);
        proc_terminate($server);
        self::assertIsFloat($answered['up']);
        self::assertLessThan(1500.0, $answered['up']);
        // Nothing answers on a port nobody serves: down (null), not an error.
        self::assertSame(['quiet' => null], BotPing::run(['quiet' => '127.0.0.2'], $quiet, 0.4));
        fclose($silent);
    }

    public function test_an_icmp_echo_to_this_machine_gives_a_time(): void
    {
        $times = BotPing::icmpResult(BotPing::icmpStart(['self' => '127.0.0.1', 'bad' => 'not-an-ip']));
        self::assertArrayNotHasKey('bad', $times, 'an address that is not IPv4 is never passed to ping');
        if ($times['self'] === null) {
            self::markTestSkipped('ping is not available on this host.');
        }
        self::assertLessThan(2000.0, $times['self']);
    }
}
