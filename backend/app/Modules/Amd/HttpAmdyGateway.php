<?php

declare(strict_types=1);

namespace App\Modules\Amd;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/** Talks to AMDY.IO with the server-side key. The key is never written to a log, a message or a response. */
final class HttpAmdyGateway implements AmdyGateway
{
    public function __construct(private readonly string $key, private readonly string $portal, private readonly string $host, private readonly int $port) {}

    public function registerIp(): AmdyReply
    {
        try {
            // No "ip" in the body: AMDY registers the address the request comes from, which is the address its detection stream will see.
            $response = Http::withToken($this->key)->acceptJson()->timeout(15)->post(rtrim($this->portal, '/').'/api/v1/ips/register', ['description' => 'Custom Dialer']);
        } catch (ConnectionException) {
            return new AmdyReply(false, 0, 'Could not reach AMDY.IO. Check the server\'s outbound internet access.');
        }
        $status = $response->status();
        $ip = $response->json('ip');
        $message = match (true) {
            $status === 200 && $response->json('ok') !== false => 'Registered'.(is_string($ip) ? ' '.$ip : '').($response->json('registered.status') === 'already_registered' ? ' (it was already registered).' : '.'),
            $status === 400 => 'AMDY could not read this server\'s IP address.',
            $status === 401 => 'AMDY rejected the API key. Check AMDY_API_KEY.',
            $status === 403 => 'The API key exists but is inactive. Activate the account at app.amdy.io.',
            $status === 502 => 'AMDY had an internal failure. Try again; give AMDY support the hint '.substr((string) $response->json('hint'), 0, 120).'.',
            default => 'AMDY answered with HTTP '.$status.'.',
        };

        return new AmdyReply($status === 200 && $response->json('ok') !== false, $status, $message);
    }

    public function detect(): AmdyReply
    {
        $socket = new AmdySocket($this->host, $this->port);
        $closeCodes = [1008 => 'AMDY closed the stream (1008): this server\'s IP is not registered. Run step 2 first.', 1001 => 'AMDY is under maintenance (1001). Try again in a few seconds.', 1011 => 'AMDY had a server error (1011). Try again.'];
        try {
            $socket->open();
            $socket->text(json_encode(['config' => ['sample_rate' => 8000, 'VID' => 'V'.date('ymdHis').random_int(1000, 9999), 'max_detection_time' => 4]], JSON_THROW_ON_ERROR));
            $silence = str_repeat("\0\0", 8000);
            for ($chunk = 0; $chunk < 6; $chunk++) {
                $socket->binary($silence);
                $reply = $socket->receive(6.0);
                if ($reply['close'] !== null) {
                    return new AmdyReply(false, 0, $closeCodes[$reply['close']] ?? 'AMDY closed the stream ('.$reply['close'].').');
                }
                if ($this->isResult($reply['text'])) {
                    return new AmdyReply(true, 101, 'The detection stream answered.', $reply['text']);
                }
            }
            $socket->text('{"eof": 1}');
            $reply = $socket->receive(6.0);
            if ($reply['close'] !== null) {
                return new AmdyReply(false, 0, $closeCodes[$reply['close']] ?? 'AMDY closed the stream ('.$reply['close'].').');
            }

            return $this->isResult($reply['text'])
                ? new AmdyReply(true, 101, 'The detection stream answered.', $reply['text'])
                : new AmdyReply(false, 101, 'The stream opened but gave no classification.');
        } catch (\RuntimeException $failure) {
            return new AmdyReply(false, 0, $failure->getMessage());
        } finally {
            $socket->close();
        }
    }

    /** CLASSIFICATION-SECONDS-CONFIDENCE, for example HUMAN-4.50-0.9950. */
    private function isResult(?string $text): bool
    {
        return is_string($text) && preg_match('/^[A-Z0-9]+-[0-9]+(\.[0-9]+)?-[0-9]+(\.[0-9]+)?$/D', $text) === 1;
    }
}
