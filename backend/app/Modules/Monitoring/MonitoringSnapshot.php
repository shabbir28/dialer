<?php

declare(strict_types=1);

namespace App\Modules\Monitoring;

use App\Modules\Provider\ProviderRead;
use App\Modules\Provider\ProviderUnavailable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

final class MonitoringSnapshot
{
    private const WINDOW = 50;
    private const FRESH_SECONDS = 120;

    public function __construct(private readonly ProviderRead $provider) {}

    public function read(int $organization): array
    {
        $asOf = now()->utc();
        try {
            $provider = $this->provider->snapshot($organization);
            if (($provider['status'] ?? null) !== 'available' || ($provider['organization_id'] ?? null) !== $organization) {
                throw new ProviderUnavailable();
            }
            $observed = Carbon::parse($provider['as_of'])->utc();
            $age = $observed->diffInSeconds($asOf, false);
            $state = $age < 0 ? 'unknown' : ($age > self::FRESH_SECONDS ? 'stale' : 'fresh');
            $health = [];
            foreach ($this->provider->infrastructureHealth($organization) as $name => $item) {
                if (($item['organization_id'] ?? null) !== $organization) {
                    throw new ProviderUnavailable();
                }
                $timestamp = Carbon::parse($item['observed_at'])->utc();
                $seconds = $timestamp->diffInSeconds($asOf, false);
                $health[] = ['name' => (string) $name, 'state' => $item['state'], 'observed_at' => $timestamp->toISOString(),
                    'freshness' => $seconds < 0 ? 'unknown' : ($seconds > self::FRESH_SECONDS ? 'stale' : 'fresh')];
            }
            $providerState = ['state' => $state, 'observed_at' => $observed->toISOString(), 'infrastructure' => $health];
        } catch (ProviderUnavailable) {
            $providerState = ['state' => 'disconnected', 'observed_at' => null, 'infrastructure' => []];
        }

        $agents = DB::table('agent_observation_events as e')->join('agent_registrations as a', 'e.agent_id', '=', 'a.id')
            ->where('a.organization_id', $organization)->whereNull('a.deleted_at')
            ->select('e.event_id', 'e.agent_id as resource_id', 'e.state as state', 'e.observed_at')
            ->orderByDesc('e.observed_at')->orderBy('e.agent_id')->orderBy('e.event_id')->limit(self::WINDOW)->get();
        $calls = DB::table('call_events')->where('organization_id', $organization)
            ->select('event_id', 'call_id as resource_id', 'kind as state', 'observed_at')
            ->orderByDesc('observed_at')->orderBy('call_id')->orderBy('event_id')->limit(self::WINDOW)->get();
        $events = [];
        foreach (['agent' => $agents, 'call' => $calls] as $source => $rows) {
            foreach ($rows as $row) {
                $key = $source.':'.$row->resource_id.':'.$row->event_id;
                $events[$key] = ['version' => 1, 'event_id' => $key, 'source' => $source, 'resource_id' => (int) $row->resource_id,
                    'state' => $row->state, 'observed_at' => Carbon::parse($row->observed_at)->utc()->toISOString()];
            }
        }
        uasort($events, static fn (array $a, array $b): int => strcmp($b['observed_at'], $a['observed_at']) ?: strcmp($a['event_id'], $b['event_id']));

        return ['version' => 1, 'source' => 'synthetic', 'organization_id' => $organization, 'as_of' => $asOf->toISOString(),
            'provider' => $providerState, 'events' => array_slice(array_values($events), 0, self::WINDOW)];
    }
}
