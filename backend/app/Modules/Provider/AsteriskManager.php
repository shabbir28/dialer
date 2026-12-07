<?php

declare(strict_types=1);

namespace App\Modules\Provider;

use RuntimeException;

/**
 * Minimal Asterisk Manager Interface client: one connection, one authenticated action, then logoff.
 * Only loopback hosts are accepted by the environment guard, and secrets never appear in messages.
 */
final class AsteriskManager
{
    public function __construct(
        private readonly string $host,
        private readonly int $port,
        private readonly string $username,
        #[\SensitiveParameter] private readonly string $secret,
        private readonly int $timeout = 5,
    ) {}

    /**
     * @param array<string, string> $fields
     * @return array<string, string> the manager's response headers
     */
    public function action(string $name, array $fields): array
    {
        $socket = @stream_socket_client('tcp://'.$this->host.':'.$this->port, $code, $message, $this->timeout);
        if ($socket === false) {
            throw new RuntimeException('The call server is not reachable.');
        }
        stream_set_timeout($socket, $this->timeout);
        try {
            fgets($socket); // greeting line
            $login = $this->send($socket, ['Action' => 'Login', 'Username' => $this->username, 'Secret' => $this->secret, 'Events' => 'off']);
            if (($login['Response'] ?? '') !== 'Success') {
                throw new RuntimeException('The call server refused the login.');
            }
            $result = $this->send($socket, ['Action' => $name] + $fields);
            $this->send($socket, ['Action' => 'Logoff'], false);

            return $result;
        } finally {
            fclose($socket);
        }
    }

    /**
     * @param resource $socket
     * @param array<string, string> $fields
     * @return array<string, string>
     */
    private function send($socket, array $fields, bool $read = true): array
    {
        $block = '';
        foreach ($fields as $key => $value) {
            if (preg_match('/[\r\n]/', $key.$value)) {
                throw new RuntimeException('Invalid call server field.');
            }
            $block .= $key.': '.$value."\r\n";
        }
        fwrite($socket, $block."\r\n");
        if (! $read) {
            return [];
        }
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
        throw new RuntimeException('The call server did not answer.');
    }
}
