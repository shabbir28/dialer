<?php

declare(strict_types=1);

namespace App\Modules\Identity;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/** The one code a Super Admin types to unblur every password in the Users table. Only its hash is kept. */
final class PasswordViewingCode
{
    private const KEY = 'users.password_view_hash';

    public static function set(string $code): void
    {
        DB::table('platform_settings')->updateOrInsert(['key' => self::KEY], ['value' => Hash::make($code), 'secret' => true, 'updated_at' => now()]);
    }

    public static function isSet(): bool
    {
        return DB::table('platform_settings')->where('key', self::KEY)->whereNotNull('value')->exists();
    }

    public static function matches(string $code): bool
    {
        $hash = DB::table('platform_settings')->where('key', self::KEY)->value('value');

        return is_string($hash) && $hash !== '' && Hash::check($code, $hash);
    }
}
