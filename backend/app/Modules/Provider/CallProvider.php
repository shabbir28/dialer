<?php

declare(strict_types=1);

namespace App\Modules\Provider;

/**
 * M04 write contract for call control. Only a mock implementation exists while development is limited to
 * synthetic telephony. A real adapter must be approved and reviewed before it can be bound in the container.
 */
interface CallProvider
{
    /** Whether this provider really performs the operation, rather than recording a simulation. */
    public function supports(string $operation): bool;

    /**
     * Ask the provider to perform one call-control operation for one organization.
     *
     * @param array<string, mixed> $parameters validated input, never raw provider payloads
     * @return array{mode: string, dispatched: bool, provider_ref: string}
     */
    public function perform(int $organizationId, string $operation, array $parameters): array;
}
