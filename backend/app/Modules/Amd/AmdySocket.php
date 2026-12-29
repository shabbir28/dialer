<?php

declare(strict_types=1);

namespace App\Modules\Amd;

/** A minimal WebSocket client over TLS (RFC 6455): handshake, masked text/binary frames, and reading text or close frames. */
final class AmdySocket
{
    /** @var resource|null */
    private $stream = null;

    public function __construct(private readonly string $host, private readonly int $port) {}

    public function open(): void
    {
        $context = stream_context_create(['ssl' => ['verify_peer' => true, 'verify_peer_name' => true, 'peer_name' => $this->host]]);
        $stream = @stream_socket_client('tls://'.$this->host.':'.$this->port, $code, $error, 10, STREAM_CLIENT_CONNECT, $context);
        if (!is_resource($stream)) {
            throw new \RuntimeException('Could not open a secure connection to '.$this->host.':'.$this->port.' ('.($error !== '' ? $error : 'no answer').').');
        }
        $this->stream = $stream;
        $key = base64_encode(random_bytes(16));
        fwrite($stream, "GET / HTTP/1.1\r\nHost: {$this->host}:{$this->port}\r\nUpgrade: websocket\r\nConnection: Upgrade\r\nSec-WebSocket-Key: {$key}\r\nSec-WebSocket-Version: 13\r\n\r\n");
        stream_set_timeout($stream, 10);
        $head = '';
        while (!str_contains($head, "\r\n\r\n") && strlen($head) < 8192) {
            $line = fgets($stream);
            if ($line === false) {
                throw new \RuntimeException('The detection service did not answer the WebSocket handshake.');
            }
            $head .= $line;
        }
        if (preg_match('#^HTTP/1\.[01] 101#', $head) !== 1) {
            throw new \RuntimeException('The detection service refused the WebSocket handshake.');
        }
    }

    public function text(string $payload): void
    {
        $this->send(1, $payload);
    }

    public function binary(string $payload): void
    {
        $this->send(2, $payload);
    }

    /** @return array{text: ?string, close: ?int} the next text message, or the close code if the service closed the stream */
    public function receive(float $seconds): array
    {
        $deadline = microtime(true) + $seconds;
        while (microtime(true) < $deadline) {
            $frame = $this->frame(max(0.1, $deadline - microtime(true)));
            if ($frame === null) {
                continue;
            }
            [$opcode, $payload] = $frame;
            if ($opcode === 1) {
                return ['text' => $payload, 'close' => null];
            }
            if ($opcode === 8) {
                return ['text' => null, 'close' => strlen($payload) >= 2 ? (int) unpack('n', substr($payload, 0, 2))[1] : 1005];
            }
            if ($opcode === 9) {
                $this->send(10, $payload);
            }
        }

        return ['text' => null, 'close' => null];
    }

    public function close(): void
    {
        if (is_resource($this->stream)) {
            fclose($this->stream);
        }
        $this->stream = null;
    }

    private function send(int $opcode, string $payload): void
    {
        $length = strlen($payload);
        $head = chr(0x80 | $opcode).($length < 126 ? chr(0x80 | $length) : ($length < 65536 ? chr(0x80 | 126).pack('n', $length) : chr(0x80 | 127).pack('J', $length)));
        $mask = random_bytes(4);
        $masked = $payload ^ str_repeat($mask, intdiv($length, 4) + 1);
        if (@fwrite($this->stream, $head.$mask.substr($masked, 0, $length)) === false) {
            throw new \RuntimeException('The detection stream closed while sending audio.');
        }
    }

    /** @return array{0: int, 1: string}|null */
    private function frame(float $seconds): ?array
    {
        stream_set_timeout($this->stream, (int) $seconds, (int) (($seconds - (int) $seconds) * 1_000_000));
        $head = $this->read(2);
        if ($head === null) {
            return null;
        }
        $opcode = ord($head[0]) & 0x0F;
        $length = ord($head[1]) & 0x7F;
        if ($length === 126) {
            $length = (int) unpack('n', (string) $this->read(2))[1];
        } elseif ($length === 127) {
            $length = (int) unpack('J', (string) $this->read(8))[1];
        }
        if ($length > 1_000_000) {
            throw new \RuntimeException('The detection service sent an unexpectedly large message.');
        }

        return [$opcode, $length === 0 ? '' : (string) $this->read($length)];
    }

    private function read(int $bytes): ?string
    {
        $data = '';
        while (strlen($data) < $bytes) {
            $part = fread($this->stream, $bytes - strlen($data));
            if ($part === false || $part === '') {
                if (feof($this->stream)) {
                    throw new \RuntimeException('The detection stream was closed by the service.');
                }

                return null;
            }
            $data .= $part;
        }

        return $data;
    }
}
