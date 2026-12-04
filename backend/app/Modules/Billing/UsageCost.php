<?php

declare(strict_types=1);

namespace App\Modules\Billing;

final class UsageCost
{
    public static function minor(int $seconds, int $microsPerMinute, string $currency): int
    {
        // Convert micros per minute to the currency's minor unit, rounding once per call, half up.
        $denominator = $currency === 'JPY' ? 60_000_000 : 600_000;

        return intdiv($seconds * $microsPerMinute + intdiv($denominator, 2), $denominator);
    }
}
