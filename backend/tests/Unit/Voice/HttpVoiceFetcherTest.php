<?php

declare(strict_types=1);

namespace Tests\Unit\Voice;

use App\Modules\Voice\AgiConnection;
use App\Modules\Voice\ChannelGone;
use App\Modules\Voice\HttpVoiceFetcher;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class HttpVoiceFetcherTest extends TestCase
{
    public function test_a_public_address_is_pinned_to_the_resolved_ip(): void
    {
        $fetcher = new HttpVoiceFetcher(fn (string $host): array => ['93.184.216.34']);
        self::assertSame(['host' => 'hooks.example.org', 'port' => 8443, 'ip' => '93.184.216.34'], $fetcher->endpoint('https://hooks.example.org:8443/voice'));
    }

    #[DataProvider('unsafe')]
    public function test_addresses_that_reach_the_internal_network_are_refused(string $url, array $resolved): void
    {
        $this->expectException(RuntimeException::class);
        (new HttpVoiceFetcher(fn (string $host): array => $resolved))->endpoint($url);
    }

    public static function unsafe(): array
    {
        return [
            'plain http' => ['http://hooks.example.org/voice', ['93.184.216.34']],
            'a name that resolves to loopback' => ['https://hooks.example.org/voice', ['127.0.0.1']],
            'a name that resolves to a private range' => ['https://hooks.example.org/voice', ['10.1.2.3']],
            'one private address among public ones' => ['https://hooks.example.org/voice', ['93.184.216.34', '192.168.1.5']],
            'cloud metadata address' => ['https://hooks.example.org/voice', ['169.254.169.254']],
            'a literal private address' => ['https://192.168.0.10/voice', []],
            'a name that does not resolve' => ['https://hooks.example.org/voice', []],
            'credentials in the address' => ['https://user:pass@hooks.example.org/voice', ['93.184.216.34']],
        ];
    }

    public function test_the_signature_covers_the_timestamp_and_the_payload(): void
    {
        $expected = hash_hmac('sha256', '1700000000.CallSid=abc', 'secret');
        self::assertSame($expected, HttpVoiceFetcher::signature('secret', '1700000000', 'CallSid=abc'));
        self::assertNotSame($expected, HttpVoiceFetcher::signature('secret', '1700000001', 'CallSid=abc'));
    }

    public function test_the_call_server_conversation_is_read_and_a_dead_channel_is_reported(): void
    {
        $listener = stream_socket_server('tcp://127.0.0.1:0');
        $client = stream_socket_client('tcp://'.stream_socket_get_name($listener, false));
        $server = stream_socket_accept($listener, 5);
        fwrite($server, "agi_request: agi://127.0.0.1\nagi_uniqueid: 1796.5\nagi_callerid: +15551230000\nagi_arg_1: 4425293660\n\n");
        $channel = new AgiConnection($client);
        self::assertSame('1796.5', $channel->variables()['uniqueid']);
        self::assertSame('4425293660', $channel->variables()['arg_1']);
        fwrite($server, "200 result=1 (ANSWER)\n");
        $reply = $channel->send('GET VARIABLE DIALSTATUS');
        self::assertSame('ANSWER', $reply->data);
        self::assertSame(1, $reply->number());
        self::assertSame("GET VARIABLE DIALSTATUS\n", fgets($server));
        fwrite($server, "511 Command Not Permitted on a dead channel or intercept routine\n");
        $this->expectException(ChannelGone::class);
        $channel->send('ANSWER');
    }
}
