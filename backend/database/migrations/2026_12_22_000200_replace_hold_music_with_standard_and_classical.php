<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    /** The first hold-music set (tracks by Kevin MacLeod), replaced by the standard Asterisk hold music and classical recordings. */
    private const REPLACED = [
        'moh-local-forecast', 'moh-lobby-time', 'moh-airport-lounge', 'moh-bossa-antigua', 'moh-easy-lemon',
        'moh-wallpaper', 'moh-carefree', 'moh-backed-vibes', 'moh-cool-vibes', 'moh-inspired',
        'moh-gymnopedie-no-1', 'moh-laid-back-guitars', 'moh-backbay-lounge', 'moh-jazz-brunch', 'moh-deliberate-thought',
    ];

    public function up(): void
    {
        // The replaced clips and their classes are archived, as Delete on the screens does; then every workspace gets the
        // current set from resources/hold-music (the first hold-music migration adds whatever a workspace is missing).
        $now = now();
        DB::table('configuration_records')->where('kind', 'audio-library')->whereNull('deleted_at')
            ->whereIn(DB::raw("fields->>'asset_ref'"), self::REPLACED)->update(['deleted_at' => $now, 'updated_at' => $now]);
        DB::table('configuration_records')->where('kind', 'music-on-hold')->whereNull('deleted_at')
            ->whereIn(DB::raw("fields->>'clips'"), self::REPLACED)->update(['deleted_at' => $now, 'updated_at' => $now]);
        (require __DIR__.'/2026_12_22_000100_add_professional_hold_music.php')->up();
    }

    public function down(): void
    {
        // The archived set stays archived; the current set is removed by rolling back the first hold-music migration.
    }
};
