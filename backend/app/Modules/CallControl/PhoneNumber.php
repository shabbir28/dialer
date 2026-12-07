<?php

declare(strict_types=1);

namespace App\Modules\CallControl;

/** Normalizes dialable numbers: digits only, and a ten-digit national number gets the leading 1. */
final class PhoneNumber
{
    public static function digits(string $value): string
    {
        $digits = preg_replace('/\D+/', '', $value) ?? '';

        return strlen($digits) === 10 ? '1'.$digits : $digits;
    }
}
