<?php

declare(strict_types=1);

namespace App\Modules\Carriers;

use App\Modules\Foundation\Http\ApiResponse;
use App\Modules\Organizations\DirectoryAccess;
use App\Modules\Voice\BotPing;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Live ping of every SIP trunk's server (an ICMP echo and a SIP OPTIONS ping, run together). Read-only; only public IPv4 addresses are probed. */
final class TrunkPingController
{
    public function __invoke(Request $request, int $organization): JsonResponse
    {
        DirectoryAccess::scope($request->user(), $organization);
        $targets = [];
        $names = [];
        $ports = [];
        foreach (DB::table('configuration_records')->where('organization_id', $organization)->where('kind', 'sip-profiles')->whereNull('deleted_at')->orderBy('name')->get(['name', 'fields']) as $i => $row) {
            $fields = json_decode((string) $row->fields, true) ?: [];
            $host = trim((string) ($fields['host'] ?? ''));
            $names[$i] = (string) $row->name;
            $ports[$i] = (int) ($fields['port'] ?? 5060) ?: 5060;
            if (TrunkAllowlist::publicIpv4($host) && in_array(strtolower((string) ($fields['transport'] ?? 'udp')), ['', 'udp'], true)) {
                $targets[$i] = $host;
            }
        }
        $echo = BotPing::icmpStart($targets);
        // The SIP ping goes to each trunk's own port; trunks on the usual port are probed together, others one by one.
        $sip = [];
        foreach (array_unique(array_intersect_key($ports, $targets)) as $port) {
            $sip += BotPing::run(array_filter($targets, fn (string $h, int $i): bool => $ports[$i] === $port, ARRAY_FILTER_USE_BOTH), $port);
        }
        $icmp = BotPing::icmpResult($echo);

        return ApiResponse::success($request, ['pings' => array_map(function (int $i) use ($names, $targets, $icmp, $sip): array {
            if (! isset($targets[$i])) {
                return ['name' => $names[$i], 'status' => 'unsupported', 'ms' => null, 'sip_ms' => null];
            }
            $ms = $icmp[$i] ?? $sip[$i] ?? null;

            return ['name' => $names[$i], 'status' => $ms === null ? 'down' : 'up', 'ms' => $ms, 'sip_ms' => $sip[$i] ?? null];
        }, array_keys($names)), 'checked_at' => now()->utc()->toISOString()])->header('Cache-Control', 'no-store');
    }
}
