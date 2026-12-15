<?php

declare(strict_types=1);

namespace App\Modules\Carriers;

use App\Modules\Monitoring\MonitoringReport;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Read-only health of the SIP trunks: how quickly each answers (milliseconds) and the recent calls that did not connect.
 * Latency comes from one SIP OPTIONS probe per trunk; call errors come from the call server's own call detail log.
 */
final class TrunkHealth
{
    private const ERRORS = 50;
    private const TAIL_BYTES = 262144;

    public function __construct(private readonly SipOptionsProbe $probe) {}

    /** @return list<array{name: string, code: ?string, host: ?string, port: ?int, status: ?string, latency_ms: ?int, reachable: ?bool}> */
    public function trunks(int $organization): array
    {
        $rows = DB::table('configuration_records')->where('organization_id', $organization)->where('kind', 'sip-profiles')->orderBy('name')->get(['name', 'fields']);
        $trunks = [];
        foreach ($rows as $row) {
            $fields = json_decode($row->fields ?? '{}', true) ?: [];
            $host = trim((string) ($fields['host'] ?? ''));
            $port = (int) ($fields['port'] ?? 5060) ?: 5060;
            $udp = in_array(strtolower((string) ($fields['transport'] ?? 'udp')), ['', 'udp'], true);
            $ms = $host !== '' && $udp ? Cache::remember('trunk-latency:'.$host.':'.$port, 20, fn () => $this->probe->milliseconds($host, $port) ?? -1) : null;
            $trunks[] = ['name' => (string) $row->name, 'code' => $fields['asset_code'] ?? null, 'host' => $host ?: null, 'port' => $host ? $port : null,
                'status' => $fields['status'] ?? null, 'latency_ms' => $ms !== null && $ms >= 0 ? $ms : null, 'reachable' => $ms === null ? null : $ms >= 0];
        }

        return $trunks;
    }

    /** @return list<array{at: string, direction: string, trunk: string, result: string, seconds: int, number: ?string}> newest first */
    public function errors(): array
    {
        $file = (string) config('dialer.asterisk.cdr_file');
        if ($file === '' || ! is_file($file) || ! is_readable($file)) {
            return [];
        }
        $handle = fopen($file, 'rb');
        $size = (int) filesize($file);
        fseek($handle, max(0, $size - self::TAIL_BYTES));
        $text = (string) stream_get_contents($handle);
        fclose($handle);
        $lines = preg_split('/\r?\n/', trim($text)) ?: [];
        if ($size > self::TAIL_BYTES) {
            array_shift($lines); // the first line is probably cut in half
        }
        $errors = [];
        foreach (array_reverse($lines) as $line) {
            $c = str_getcsv($line);
            if (count($c) < 15 || $c[14] === 'ANSWERED' || $c[14] === '') {
                continue;
            }
            $trunk = $this->trunkOf($c[5].' '.$c[6]);
            if ($trunk === null) {
                continue;
            }
            $inbound = str_starts_with($c[3], 'from-trunk');
            $errors[] = ['at' => \Carbon\CarbonImmutable::parse($c[9], 'UTC')->toISOString(), 'direction' => $inbound ? 'inbound' : 'outbound', 'trunk' => $trunk,
                'result' => strtolower(str_replace('_', ' ', $c[14])), 'seconds' => (int) $c[12], 'number' => MonitoringReport::mask($inbound ? $c[1] : $c[2])];
            if (count($errors) >= self::ERRORS) {
                break;
            }
        }

        return $errors;
    }

    /** The trunk named in a call's channels: anything that is not an extension or a browser line. */
    private function trunkOf(string $channels): ?string
    {
        preg_match_all('#PJSIP/([A-Za-z0-9_.]+)-[0-9a-f]+#', $channels, $m);
        foreach ($m[1] as $name) {
            if (! ctype_digit($name) && ! str_starts_with($name, 'sa')) {
                return $name;
            }
        }

        return null;
    }
}
