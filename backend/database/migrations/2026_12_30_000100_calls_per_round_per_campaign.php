<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('campaign_dialer_settings', function (Blueprint $table): void {
            // The most new calls the auto dialer places for the whole campaign in one round (set on Call Monitoring); 30 was the fixed figure before.
            $table->unsignedSmallInteger('calls_per_round')->default(30);
        });
    }

    public function down(): void
    {
        Schema::table('campaign_dialer_settings', fn (Blueprint $table) => $table->dropColumn('calls_per_round'));
    }
};
