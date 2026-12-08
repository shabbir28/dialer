<?php

declare(strict_types=1);

namespace App\Modules\Voice;

interface VoiceFetcher
{
    /**
     * @param array<string, string> $parameters
     * @throws \RuntimeException when the endpoint cannot be used (unsafe address, error, timeout, too large, not XML)
     */
    public function fetch(VoiceRoute $route, string $url, string $method, array $parameters): string;
}
