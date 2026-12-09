<?php

declare(strict_types=1);

namespace App\Modules\Provider;

final class MockProvider implements ProviderRead
{
    public const AS_OF = "2026-12-01T09:30:00Z";

    public function __construct(private readonly ObservationProjector $projector) {}

    public function snapshot(int $organizationId): array
    {
        return [
            "source" => "synthetic",
            "organization_id" => $organizationId,
            "as_of" => self::AS_OF,
            "status" => "available",
            "native_status" => "unverified",
            "capabilities" => ["health.read", "campaigns.read", "agents.read", "events.read"],
            ...$this->projector->readResult([
                "status" => "ok",
                "events" => $this->events($organizationId),
            ], $organizationId),
        ];
    }

    public function events(int $organizationId): array
    {
        $fixture = fn(
            int $sequence,
            string $kind,
            string $id,
            string $label,
            string $state,
            string $time,
        ) => [
            "organization_id" => $organizationId,
            "kind" => $kind,
            "provider_id" => "mock:" . $organizationId . ":" . $id,
            "event_id" => "mock:" . $organizationId . ":evt-" . $sequence,
            "label" => $label,
            "state" => $state,
            "observed_at" => "2026-12-01T" . $time . "Z",
        ];
        $first = $fixture(1, "agent", "operator-01", "Operator 01", "available", "09:28:00");
        return [
            $first,
            $fixture(4, "agent", "operator-01", "Operator 01", "connected", "09:30:00"),
            $fixture(2, "agent", "operator-01", "Operator 01", "paused", "09:29:00"),
            $first,
            $fixture(3, "agent", "operator-02", "Operator 02", "offline", "09:29:40"),
            $fixture(5, "agent", "operator-03", "Operator 03", "unrecognized", "09:29:50"),
            $fixture(6, "campaign", "service-desk", "Service desk", "active", "09:30:00"),
            $fixture(7, "campaign", "renewals", "Renewals", "paused", "09:28:00"),
        ];
    }

    public function infrastructureHealth(int $organizationId): array
    {
        return [
            "lab-server" => [
                "organization_id" => $organizationId,
                "state" => "online",
                "observed_at" => self::AS_OF,
            ],
            "lab-trunk" => [
                "organization_id" => $organizationId,
                "state" => "offline",
                "observed_at" => self::AS_OF,
            ],
        ];
    }

    public function campaignOperations(int $organizationId, string $providerId): ?array
    {
        $prefix = 'mock:'.$organizationId.':';
        if (!str_starts_with($providerId, $prefix)) return null;
        $fixtures = json_decode(file_get_contents(resource_path('fixtures/campaign-operations.json')), true, flags: JSON_THROW_ON_ERROR);
        return $fixtures[substr($providerId, strlen($prefix))] ?? null;
    }

    public function callEvents(int $organizationId, string $scenario): array
    {
        $fixture = static fn(string $event, string $call, string $leg, string $kind, string $time): array => [
            "organization_id" => $organizationId,
            "event_id" => $event,
            "correlation_id" => $call,
            "leg_ref" => $leg,
            "kind" => $kind,
            "observed_at" => "2026-12-01T" . $time . "Z",
            "direction" => $call === "case-02" ? "inbound" : "outbound",
            "queue_code" => $call === "case-02" ? "service-desk" : null,
            // Fictional 555-01xx numbers; the party is reported on each call's final hang-up only.
            "customer_number" => $call === "case-02" ? "+15550100142" : "+15550100117",
            "hangup_party" => match ($event) { "c01-04" => "agent", "c02-02" => "customer", default => null },
        ];
        $first = $fixture("c01-01", "case-01", "intake", "started", "09:24:00");
        $last = $fixture("c02-02", "case-02", "queue", "ended", "09:29:00");
        return match ($scenario) {
            "complete" => [
                $fixture("c01-04", "case-01", "service", "ended", "09:28:00"),
                $first,
                $fixture("c01-02", "case-01", "intake", "ended", "09:26:00"),
                $fixture("c01-03", "case-01", "service", "started", "09:25:00"),
                $fixture("c01-05", "case-01", "service", "answered", "09:25:45"),
                $first,
            ],
            "partial" => [$last],
            "recovered" => [$last, $fixture("c02-01", "case-02", "queue", "started", "09:27:40")],
            default => throw new ProviderUnavailable(),
        };
    }
}
