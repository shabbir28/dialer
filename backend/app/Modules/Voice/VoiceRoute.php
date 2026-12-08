<?php

declare(strict_types=1);

namespace App\Modules\Voice;

/** A number that is routed to programmable voice, with everything needed to ask its endpoint what to do. */
final class VoiceRoute
{
    public function __construct(
        public readonly int $organizationId,
        public readonly string $number,
        public readonly string $url,
        public readonly string $method,
        public readonly ?string $fallbackUrl,
        public readonly ?string $secret,
        public readonly int $timeoutMs,
    ) {}
}
