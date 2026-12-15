<?php

declare(strict_types=1);

namespace App\Modules\Carriers;

/**
 * Measures how fast a SIP trunk answers: one OPTIONS request (the same keep-alive a call server sends) over UDP.
 * Any SIP reply counts, because it proves the carrier is reachable. No call is placed.
 */
class SipOptionsProbe
{
    public function __construct(private readonly float $timeout = 1.5) {}

    /** Round-trip time in milliseconds, or null when nothing answered in time. */
    public function milliseconds(string $host, int $port): ?int
    {
        if ($port < 1 || $port > 65535 || filter_var($host, FILTER_VALIDATE_IP) === false && ! preg_match('/^[A-Za-z0-9.-]{1,253}$/D', $host)) {
            return null;
        }
        $socket = @stream_socket_client('udp://'.(str_contains($host, ':') ? '['.$host.']' : $host).':'.$port, $code, $message, $this->timeout);
        if ($socket === false) {
            return null;
        }
        try {
            $id = bin2hex(random_bytes(8));
            $request = "OPTIONS sip:{$host}:{$port} SIP/2.0\r\nVia: SIP/2.0/UDP 0.0.0.0:5060;branch=z9hG4bK{$id};rport\r\nMax-Forwards: 70\r\n"
                ."From: <sip:health@dialer.invalid>;tag={$id}\r\nTo: <sip:{$host}:{$port}>\r\nCall-ID: {$id}@dialer.invalid\r\nCSeq: 1 OPTIONS\r\n"
                ."User-Agent: dialer-health\r\nAccept: application/sdp\r\nContent-Length: 0\r\n\r\n";
            $started = hrtime(true);
            fwrite($socket, $request);
            stream_set_timeout($socket, (int) $this->timeout, (int) (($this->timeout - (int) $this->timeout) * 1_000_000));
            $reply = fread($socket, 2048);

            return is_string($reply) && str_starts_with($reply, 'SIP/2.0') ? max(1, (int) round((hrtime(true) - $started) / 1_000_000)) : null;
        } finally {
            fclose($socket);
        }
    }
}
