<?php

declare(strict_types=1);

namespace App\Modules\Identity;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Sign-in attempts: who, outcome, address. Never the password, code or submitted email of an unknown account. */
final class LoginHistory
{
    public static function record(Request $request, ?int $userId, string $outcome): void
    {
        DB::table('login_events')->insert([
            'user_id' => $userId, 'outcome' => $outcome, 'ip' => $request->ip(),
            'user_agent' => mb_substr((string) $request->userAgent(), 0, 255) ?: null, 'created_at' => now(),
        ]);
    }

    public static function rows(int $userId, int $page, int $limit)
    {
        return DB::table('login_events')->where('user_id', $userId)->orderByDesc('id')
            ->paginate($limit, ['id', 'outcome', 'ip', 'user_agent', 'created_at'], 'page', $page);
    }
}
