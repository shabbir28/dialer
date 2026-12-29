<?php

declare(strict_types=1);

namespace App\Modules\Amd;

/** What AMDY answered: ok, the HTTP status (0 = unreachable), a plain message and, for detection, the result string. */
final class AmdyReply
{
    public function __construct(public readonly bool $ok, public readonly int $status, public readonly string $message, public readonly ?string $result = null) {}
}
