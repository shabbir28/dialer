<?php

declare(strict_types=1);

namespace App\Modules\Compliance;

use App\Modules\CallControl\PhoneNumber;
use Illuminate\Support\Facades\DB;

/** The internal DNC list (VICIdial's SYSTEM_INTERNAL): a number on it is never dialed. Numbers are kept as digits, ten digit numbers with the leading 1. */
final class DncNumbers
{
    /** A usable phone number as digits, or null. */
    public static function normalize(string $value): ?string
    {
        $digits = PhoneNumber::digits(trim($value));

        return preg_match('/^[0-9]{7,15}$/D', $digits) === 1 ? $digits : null;
    }

    /** @return array<string, true> every DNC number of the organization, keyed by digits */
    public static function all(int $organization): array
    {
        return array_fill_keys(DB::table('dnc_numbers')->where('organization_id', $organization)->pluck('phone')->all(), true);
    }

    public static function contains(int $organization, string $number): bool
    {
        $digits = self::normalize($number);

        return $digits !== null && DB::table('dnc_numbers')->where('organization_id', $organization)->where('phone', $digits)->exists();
    }
}
