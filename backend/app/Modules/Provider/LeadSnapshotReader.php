<?php

declare(strict_types=1);

namespace App\Modules\Provider;

interface LeadSnapshotReader
{
    /** Return scoped synthetic observations with a reference, custom attributes and observation time. */
    public function leads(int $organization): array;
}
