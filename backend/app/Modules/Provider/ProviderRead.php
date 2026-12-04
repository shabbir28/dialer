<?php

declare(strict_types=1);

namespace App\Modules\Provider;

interface ProviderRead
{
    /** Return normalized observations for exactly one authorized organization. */
    public function snapshot(int $organizationId): array;

    /** Return deterministic, scoped, synthetic source events for local projections. */
    public function events(int $organizationId): array;

    /** Read-only carrier/server inventory samples indexed by the provider's local key. */
    public function infrastructureHealth(int $organizationId): array;

    public function callEvents(int $organizationId, string $scenario): array;

    /** Return the observed campaign's counters and working queue at the snapshot time. */
    public function campaignOperations(int $organizationId, string $providerId): ?array;
}
