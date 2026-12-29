<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Answering machine detection is for auto-dialed calls only: a manual call is connected at once, never held while the customer is
 * listened to. Campaigns that were set to "manual" or "both" while it was being tested go back to "auto".
 */
return new class extends Migration {
    public function up(): void
    {
        DB::table('campaign_dialer_settings')->where('amd_calls', '<>', 'auto')->update(['amd_calls' => 'auto']);
    }

    public function down(): void
    {
        // The earlier values were test settings and are not restored.
    }
};
