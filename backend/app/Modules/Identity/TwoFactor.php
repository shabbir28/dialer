<?php

declare(strict_types=1);

namespace App\Modules\Identity;

use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/** Rules for the second login factor, shared by sign-in and the enrolment endpoints. */
final class TwoFactor
{
    public static function enabled(User $user): bool
    {
        return $user->two_factor_secret !== null && $user->two_factor_confirmed_at !== null;
    }

    /** Accepts an authenticator code or a single-use recovery code. */
    public static function check(User $user, string $input): bool
    {
        return DB::transaction(function () use ($user, $input): bool {
            $fresh = User::query()->whereKey($user->id)->lockForUpdate()->first();
            if (! $fresh || $fresh->two_factor_secret === null) {
                return false;
            }
            $input = trim($input);
            $step = Totp::verify(Crypt::decryptString($fresh->two_factor_secret), $input, null, $fresh->two_factor_last_step);
            if ($step !== null) {
                $fresh->forceFill(['two_factor_last_step' => $step])->save();

                return true;
            }
            $hashes = json_decode((string) $fresh->two_factor_recovery_codes, true) ?: [];
            $hash = hash('sha256', strtolower($input));
            $index = array_search($hash, $hashes, true);
            if ($index === false) {
                return false;
            }
            unset($hashes[$index]);
            $fresh->forceFill(['two_factor_recovery_codes' => json_encode(array_values($hashes))])->save();

            return true;
        });
    }

    /** @return array{0: list<string>, 1: string} plain codes and the JSON of their hashes */
    public static function recoveryCodes(): array
    {
        $plain = [];
        for ($i = 0; $i < 8; $i++) {
            $plain[] = substr(bin2hex(random_bytes(5)), 0, 5).'-'.substr(bin2hex(random_bytes(5)), 0, 5);
        }

        return [$plain, json_encode(array_map(fn (string $code): string => hash('sha256', $code), $plain))];
    }

    public static function clear(User $user): void
    {
        $user->forceFill(['two_factor_secret' => null, 'two_factor_confirmed_at' => null, 'two_factor_recovery_codes' => null, 'two_factor_last_step' => null])->save();
    }
}
