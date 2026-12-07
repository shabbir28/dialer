<?php

declare(strict_types=1);

namespace App\Modules\Provider;

use Illuminate\Support\Str;

/** Accepts every request and contacts nothing. The result says so, so callers never mistake it for a live call. */
final class MockCallProvider implements CallProvider
{
    public function supports(string $operation): bool
    {
        return false;
    }

    public function perform(int $organizationId, string $operation, array $parameters): array
    {
        return ['mode' => 'simulation', 'dispatched' => false, 'provider_ref' => 'mock:'.$organizationId.':'.Str::uuid()];
    }
}
