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
    /** A call still in progress is only listed for this long (a call that never got an end event stays out of the list after that). */
    private const LIVE_MINUTES = 30;
    /** An outbound call with no ringing or answer after this many seconds is reported while it is still going. */
    private const LIVE_SILENT_SECONDS = 8;

    public function __construct(private readonly SipOptionsProbe $probe) {}

    /** Calls older than this do not say anything about how the trunk carries calls now. */
    private const RECENT_MINUTES = 60;
    /** What each trunk's last calls say, per request: [organization => ['errors' => list, 'outcomes' => host => direction => list<string>]]. */
    private array $scans = [];

    /**
     * Each trunk with its probe result (reachable, ms) and what its real calls of the last hour say: outbound and inbound are each
     * ok, degraded (the last call failed), failing (the last two failed) or unknown (no recent call), with a sentence that says why.
     *
     * @return list<array{name: string, code: ?string, host: ?string, port: ?int, status: ?string, latency_ms: ?int, reachable: ?bool, outbound: array{state: string, reason: string}, inbound: array{state: string, reason: string}}>
     */
    public function trunks(int $organization): array
    {
        $outcomes = $this->scan($organization)['outcomes'];
        $trunks = [];
        foreach ($this->probes($organization) as $trunk) {
            $seen = $trunk['host'] !== null ? ($outcomes[$trunk['host']] ?? []) : [];
            $trunks[] = $trunk + ['outbound' => $this->carried($seen['outbound'] ?? [], 'outbound', $trunk['reachable']), 'inbound' => $this->carried($seen['inbound'] ?? [], 'inbound', $trunk['reachable'])];
        }

        return $trunks;
    }

    /**
     * @param list<string> $outcomes newest first: ok, carrier (the carrier side failed) or unanswered (an inbound call no agent answered)
     * @return array{state: string, reason: string}
     */
    private function carried(array $outcomes, string $direction, ?bool $reachable): array
    {
        if ($reachable === false) {
            return ['state' => 'failing', 'reason' => 'The trunk does not answer SIP checks, so '.$direction.' calls cannot be carried.'];
        }
        if ($outcomes === []) {
            return ['state' => 'unknown', 'reason' => 'No '.$direction.' call on this trunk in the last hour.'];
        }
        $bad = $direction === 'outbound' ? 'carrier' : 'unanswered';
        $failed = 0;
        foreach ($outcomes as $outcome) {
            if ($outcome !== $bad) {
                break;
            }
            $failed++;
        }
        if ($failed === 0) {
            return ['state' => 'ok', 'reason' => 'The last '.$direction.' call on this trunk went through.'];
        }
        $reason = $direction === 'outbound'
            ? 'Outbound calls are not reaching the customer from the carrier side: the last '.$failed.' call'.($failed === 1 ? '' : 's').' got no ringing or were answered by the carrier itself.'
            : 'Inbound calls reach our server but no agent answers them: the last '.$failed.' call'.($failed === 1 ? '' : 's').' ended unanswered.';

        return ['state' => $failed >= 2 ? 'failing' : 'degraded', 'reason' => $reason];
    }

    /** @return list<array{name: string, code: ?string, host: ?string, port: ?int, status: ?string, latency_ms: ?int, reachable: ?bool}> */
    private function probes(int $organization): array
    {
        $rows = DB::table('configuration_records')->where('organization_id', $organization)->where('kind', 'sip-profiles')->whereNull('deleted_at')->orderBy('name')->get(['name', 'fields']);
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
     * @return list<array{at: string, direction: string, trunk: string, result: string, seconds: int, number: ?string, side: string, reason: string, cause: ?string, ringing: ?bool, ping_ms: ?int, live: bool}>
     */
    public function errors(int $organization): array
    {
        return $this->scan($organization)['errors'];
    }

    /** @return array{errors: list<array<string, mixed>>, outcomes: array<string, array<string, list<string>>>} */
    private function scan(int $organization): array
    {
        return $this->scans[$organization] ??= $this->read($organization);
    }

    /** @return array{errors: list<array<string, mixed>>, outcomes: array<string, array<string, list<string>>>} */
    private function read(int $organization): array
    {
        // Finished calls of the last days, and the calls still in progress, so a call with a problem shows up while it is happening.
        $calls = DB::table('call_records')->where('organization_id', $organization)
            ->where(fn ($query) => $query->where(fn ($done) => $done->where('state', 'completed')->where('started_at', '>=', now()->subDays(self::DAYS))
                ->orWhere(fn ($live) => $live->where('state', '!=', 'completed')->where('started_at', '>=', now()->subMinutes(self::LIVE_MINUTES))))
            )->orderByDesc('started_at')->orderByDesc('id')->limit(self::SCAN)
            ->get(['id', 'direction', 'started_at', 'customer_number', 'state']);
        $legs = DB::table('call_legs')->whereIn('call_id', $calls->pluck('id')->all() ?: [0])->get()->groupBy('call_id');
        $errors = [];
        $outcomes = [];
        $pings = [];
        foreach ($this->probes($organization) as $known) {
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
            $live = $call->state !== 'completed';
            $why = $live ? $this->liveProblem($trunk[1], (string) $call->direction) : CallFailure::explain($trunk[1], $agent, (string) $call->direction, $call->customer_number);
            $host = $this->hostOf($trunk[0]);
            if ($host !== null && \Carbon\CarbonImmutable::parse($call->started_at)->greaterThan(now()->subMinutes(self::RECENT_MINUTES)) && ! ($live && $why === null)) {
                // What this call says about the trunk: it went through, the carrier side failed it, or no agent answered it. Busy, no answer and the like say nothing about the trunk.
                $outcome = $why === null ? 'ok' : ($why['side'] === 'carrier' ? 'carrier' : ($why['result'] === 'not answered' ? 'unanswered' : null));
                if ($outcome !== null) {
                    $outcomes[$host][(string) $call->direction][] = $outcome;
                }
            }
            if ($why === null || count($errors) >= self::ERRORS) {
                continue;
            }
            $errors[] = ['live' => $live, 'at' => \Carbon\CarbonImmutable::parse($call->started_at)->utc()->toISOString(), 'direction' => (string) $call->direction, 'trunk' => $trunk[0],
                'number' => $call->customer_number ? MonitoringReport::mask((string) $call->customer_number) : null] + $why
                + ['ping_ms' => $pings[$this->hostOf($trunk[0]) ?? ''] ?? null];
        }

        return ['errors' => $errors, 'outcomes' => $outcomes];
    }

    /**
     * A problem with an outbound call that is still going: the trunk leg has been up for a while with no ringing and no answer,
     * or the carrier's own equipment answered at once. Nothing is reported for a call that is ringing or talking normally.
     *
     * @return array{result: string, side: string, reason: string, cause: ?string, ringing: ?bool, seconds: int}|null
     */
    private function liveProblem(object $trunk, string $direction): ?array
    {
        if ($direction !== 'outbound' || $trunk->started_at === null) {
            return null;
        }
        $start = \Carbon\CarbonImmutable::parse((string) $trunk->started_at);
        $seconds = max(0, (int) $start->diffInSeconds(now(), true));
        if ($trunk->answered_at !== null) {
            $delay = (int) $start->diffInSeconds(\Carbon\CarbonImmutable::parse((string) $trunk->answered_at), true);

            return $delay <= CallFailure::EARLY_ANSWER_SECONDS
                ? ['result' => 'answered by carrier', 'side' => 'carrier', 'cause' => null, 'ringing' => null, 'seconds' => $seconds,
                    'reason' => 'In progress: the carrier answered '.$delay.' s after the call left us, too fast for a person. An announcement or intercept on the carrier side answered, not the customer.']
                : null;
        }
        if ($trunk->ringing_at !== null || $trunk->progress_at !== null || $seconds < self::LIVE_SILENT_SECONDS) {
            return null;
        }

        return ['result' => 'no ringing', 'side' => 'carrier', 'cause' => null, 'ringing' => false, 'seconds' => $seconds,
            'reason' => 'In progress: the carrier has sent no ringing for '.$seconds.' s. The call may not be reaching the customer.'];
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
