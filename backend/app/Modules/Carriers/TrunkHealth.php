<?php

declare(strict_types=1);

namespace App\Modules\Carriers;

use App\Modules\Monitoring\MonitoringReport;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Read-only health of the SIP trunks: how quickly each answers (milliseconds) and the recent calls that did not connect.
 * Latency comes from one SIP OPTIONS probe per trunk; call errors come from the workspace's own call records and the reasons
 * the call server gave for them (see CallFailure).
 */
final class TrunkHealth
{
    private const ERRORS = 50;
    /** Calls read per request, and how far back. */
    private const SCAN = 500;
    private const DAYS = 7;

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

    /**
     * The recent calls on a trunk that did not reach the other party, newest first, each with the side to look at (carrier,
     * server, customer, number or agent) and why, from what the call server reported for the call's legs.
     *
     * @return list<array{at: string, direction: string, trunk: string, result: string, seconds: int, number: ?string, side: string, reason: string, cause: ?string, ringing: ?bool, ping_ms: ?int}>
     */
    public function errors(int $organization): array
    {
        $calls = DB::table('call_records')->where('organization_id', $organization)->where('state', 'completed')
            ->where('started_at', '>=', now()->subDays(self::DAYS))->orderByDesc('started_at')->orderByDesc('id')->limit(self::SCAN)
            ->get(['id', 'direction', 'started_at', 'customer_number']);
        $legs = DB::table('call_legs')->whereIn('call_id', $calls->pluck('id')->all() ?: [0])->get()->groupBy('call_id');
        $errors = [];
        $pings = [];
        foreach ($this->trunks($organization) as $known) {
            if ($known['host'] !== null && $known['latency_ms'] !== null) {
                $pings[$known['host']] = (int) $known['latency_ms'];
            }
        }
        foreach ($calls as $call) {
            $trunk = null;
            $agent = null;
            foreach ($legs->get($call->id, collect()) as $leg) {
                $name = $this->trunkOf((string) $leg->leg_ref);
                if ($name !== null) {
                    $trunk ??= [$name, $leg];
                } else {
                    $agent ??= $leg;
                }
            }
            if ($trunk === null) {
                continue;   // an internal call between extensions: not a trunk error
            }
            $why = CallFailure::explain($trunk[1], $agent, (string) $call->direction, $call->customer_number);
            if ($why === null) {
                continue;
            }
            $errors[] = ['at' => \Carbon\CarbonImmutable::parse($call->started_at)->utc()->toISOString(), 'direction' => (string) $call->direction, 'trunk' => $trunk[0],
                'number' => $call->customer_number ? MonitoringReport::mask((string) $call->customer_number) : null] + $why
                + ['ping_ms' => $pings[$this->hostOf($trunk[0]) ?? ''] ?? null];
            if (count($errors) >= self::ERRORS) {
                break;
            }
        }

        return $errors;
    }

    /** The address a call-server trunk name stands for: a generated trunk (trk-66-135-28-68) names its address, the carrier trunk is set in config. */
    private function hostOf(string $trunk): ?string
    {
        if (preg_match('/^trk-([0-9]{1,3})-([0-9]{1,3})-([0-9]{1,3})-([0-9]{1,3})$/D', $trunk, $m) === 1) {
            return $m[1].'.'.$m[2].'.'.$m[3].'.'.$m[4];
        }

        return $trunk === \App\Modules\Provider\AsteriskCallProvider::TRUNK ? (config('dialer.carrier_trunk_host') ?: null) : null;
    }

    /** The trunk named in a call's channels: anything that is not an extension or a browser line. */
    private function trunkOf(string $channel): ?string
    {
        if (preg_match('#^PJSIP/([A-Za-z0-9_.-]+)-[0-9a-f]{6,}$#D', $channel, $m) !== 1) {
            return null;
        }

        return ctype_digit($m[1]) || str_starts_with($m[1], 'sa-') ? null : $m[1];
    }
}
