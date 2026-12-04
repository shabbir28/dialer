<?php

declare(strict_types=1);

namespace App\Modules\Provider;

use DateTimeImmutable;
use DateTimeZone;
use Throwable;

final class ObservationProjector
{
    private const STATES = [
        "agent" => ["available", "paused", "connected", "wrap_up", "offline"],
        "campaign" => ["active", "paused", "inactive"],
    ];

    /** Normalize a fixture read result without retaining upstream errors or metadata. */
    public function readResult(array $result, int $organization): array
    {
        if (($result["status"] ?? null) !== "ok" || !is_array($result["events"] ?? null)) {
            throw new ProviderUnavailable();
        }

        return $this->project($result["events"], $organization);
    }

    /** Keep the most recent observation for each scoped provider identity. */
    public function project(array $events, int $organization): array
    {
        $seen = [];
        $records = ["agent" => [], "campaign" => []];
        $duplicates = $stale = 0;
        foreach ($events as $raw) {
            if (!is_array($raw) || ($raw["organization_id"] ?? null) !== $organization) {
                throw new ProviderUnavailable();
            }
            $kind = $raw["kind"] ?? null;
            $id = $raw["provider_id"] ?? null;
            $event = $raw["event_id"] ?? null;
            $label = $raw["label"] ?? null;
            $time = $raw["observed_at"] ?? null;
            if (
                !is_string($kind) ||
                !isset(self::STATES[$kind]) ||
                !$this->identifier($id) ||
                !$this->identifier($event) ||
                !is_string($label) ||
                trim($label) === "" ||
                strlen($label) > 100 ||
                !is_string($time) ||
                !preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d(?:Z|[+-]\d\d:\d\d)$/D', $time)
            ) {
                throw new ProviderUnavailable();
            }
            try {
                $stamp = new DateTimeImmutable($time);
            } catch (Throwable) {
                throw new ProviderUnavailable();
            }
            if (DateTimeImmutable::getLastErrors()) {
                throw new ProviderUnavailable();
            }
            $record = [
                "provider_id" => $id,
                "label" => $label,
                "state" => in_array($raw["state"] ?? null, self::STATES[$kind], true)
                    ? $raw["state"]
                    : "unknown",
                "observed_at" => $stamp->setTimezone(new DateTimeZone("UTC"))->format("Y-m-d\TH:i:s\Z"),
                "event_id" => $event,
            ];
            if (isset($seen[$event])) {
                if ($seen[$event] !== [$kind, $record]) {
                    throw new ProviderUnavailable();
                }
                $duplicates++;
                continue;
            }
            $seen[$event] = [$kind, $record];
            $previous = $records[$kind][$id] ?? null;
            if (
                $previous &&
                [$record["observed_at"], $event] <= [$previous["observed_at"], $previous["event_id"]]
            ) {
                $stale++;
                continue;
            }
            $records[$kind][$id] = $record;
        }

        ksort($records["agent"], SORT_STRING);
        ksort($records["campaign"], SORT_STRING);
        return [
            "agents" => array_values($records["agent"]),
            "campaigns" => array_values($records["campaign"]),
            "ignored_duplicates" => $duplicates,
            "ignored_stale" => $stale,
        ];
    }

    private function identifier(mixed $value): bool
    {
        return is_string($value) && preg_match('/^[A-Za-z0-9_.:-]{1,120}$/D', $value) === 1;
    }
}
