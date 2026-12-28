<?php

declare(strict_types=1);

namespace App\Modules\Provider;

use Generator;
use RuntimeException;

/**
 * Read-only listener on the Asterisk Manager Interface. It logs in once with call events switched on and yields every
 * event as a header map. It sends no other action, and secrets never appear in its messages.
 */
final class AsteriskEventStream
{
    public function __construct(
        private readonly string $host,
        private readonly int $port,
        private readonly string $username,
        #[\SensitiveParameter] private readonly string $secret,
    ) {}

    /**
     * Blocks while connected. An idle second yields null so the caller can do housekeeping.
     *
     * @return Generator<int, array<string, string>|null>
     */
    public function events(): Generator
    {
        $socket = @stream_socket_client('tcp://'.$this->host.':'.$this->port, $code, $message, 5);
        if ($socket === false) {
            throw new RuntimeException('The call server is not reachable.');
        }
        try {
            stream_set_timeout($socket, 5);
            fgets($socket); // greeting line
            fwrite($socket, "Action: Login\r\nUsername: ".$this->username."\r\nSecret: ".$this->secret."\r\nEvents: call,agent,user,class\r\n\r\n");
            $first = $this->block($socket);
            if (($first['Response'] ?? '') !== 'Success') {
                throw new RuntimeException('The call server refused the login.');
            }
            stream_set_timeout($socket, 1);
            while (! feof($socket)) {
                $event = $this->block($socket);
                if ($event === null && feof($socket)) {
                    break;
                }
                yield $event;
            }
        } finally {
            fclose($socket);
        }
        throw new RuntimeException('The call server closed the connection.');
    }

    /**
     * @param resource $socket
     * @return array<string, string>|null null when nothing arrived before the timeout
     */
    private function block($socket): ?array
    {
        $headers = [];
        while (($line = fgets($socket)) !== false) {
            $line = rtrim($line, "\r\n");
            if ($line === '') {
                if ($headers !== []) {
                    return $headers;
                }
                continue;
            }
            [$key, $value] = array_pad(explode(': ', $line, 2), 2, '');
            $headers[$key] = $value;
        }

        return $headers === [] ? null : $headers;
    }
}
