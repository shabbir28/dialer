<?php

declare(strict_types=1);

namespace App\Modules\Foundation;

interface Readiness
{
    public function available(): bool;
}
