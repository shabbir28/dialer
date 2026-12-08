<?php

declare(strict_types=1);

namespace App\Modules\Voice;

use App\Modules\Inbound\NumberConfiguration;
use RuntimeException;

/**
 * Asks a voice endpoint what to do. The address must be a public https one, the host name is resolved here and the
 * connection is pinned to a public address (so a name cannot be pointed at the internal network between the check and the
 * connection), redirects are never followed, and the reply is limited in size and time.
 */
final class HttpVoiceFetcher implements VoiceFetcher
{
    /** @param (callable(string): list<string>)|null $resolver host name => IPv4 addresses */
    public function __construct(private readonly mixed $resolver = null) {}

    public function fetch(VoiceRoute $route, string $url, string $method, array $parameters): string
    {
        $target = $this->endpoint($url);
        $timestamp = (string) time();
        $query = http_build_query($parameters);
        $request = $method === 'GET' ? $url.(str_contains($url, '?') ? '&' : '?').$query : $url;
        $headers = ['Accept: text/xml, application/xml', 'User-Agent: Dialer-Voice/1'];
        if ($route->secret !== null) {
            $headers[] = 'X-Dialer-Timestamp: '.$timestamp;
            $headers[] = 'X-Dialer-Signature: '.self::signature($route->secret, $timestamp, $method === 'GET' ? $request : $query);
        }
        $body = '';
        $handle = curl_init($request);
        curl_setopt_array($handle, [
            CURLOPT_CUSTOMREQUEST => $method, CURLOPT_HTTPHEADER => $headers, CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_RESOLVE => [$target['host'].':'.$target['port'].':'.$target['ip']],
            CURLOPT_TIMEOUT_MS => max(1000, min(30000, $route->timeoutMs)), CURLOPT_CONNECTTIMEOUT_MS => 3000,
            CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_WRITEFUNCTION => static function ($curl, string $chunk) use (&$body): int {
                $body .= $chunk;

                return strlen($body) > MoxmlParser::MAX_BYTES ? 0 : strlen($chunk);
            },
        ]);
        if ($method === 'POST') {
            curl_setopt($handle, CURLOPT_POSTFIELDS, $query);
        }
        $ok = curl_exec($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        $type = (string) curl_getinfo($handle, CURLINFO_CONTENT_TYPE);
        curl_close($handle);
        if ($ok === false || $status < 200 || $status > 299) {
            throw new RuntimeException('The voice endpoint did not answer with success.');
        }
        if (stripos($type, 'xml') === false) {
            throw new RuntimeException('The voice endpoint did not send an XML document.');
        }

        return $body;
    }

    /** @return array{host: string, port: int, ip: string} */
    public function endpoint(string $url): array
    {
        if (!NumberConfiguration::publicHttpsUrl($url)) {
            throw new RuntimeException('The voice address is not a public https address.');
        }
        $parts = parse_url($url);
        $host = strtolower(trim((string) $parts['host'], '[]'));
        $addresses = filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false ? [$host]
            : ($this->resolver !== null ? ($this->resolver)($host) : (gethostbynamel($host) ?: []));
        if ($addresses === []) {
            throw new RuntimeException('The voice host could not be resolved.');
        }
        foreach ($addresses as $address) {
            if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
                throw new RuntimeException('The voice host points at a private address.');
            }
        }

        return ['host' => $host, 'port' => (int) ($parts['port'] ?? 443), 'ip' => $addresses[0]];
    }

    /** HMAC-SHA256 over "timestamp.payload": the form body of a POST, or the full address of a GET. */
    public static function signature(string $secret, string $timestamp, string $payload): string
    {
        return hash_hmac('sha256', $timestamp.'.'.$payload, $secret);
    }
}
