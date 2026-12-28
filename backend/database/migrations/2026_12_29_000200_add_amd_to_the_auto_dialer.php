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
            // Answering machine detection is off until someone switches it on for the whole campaign.
            $table->boolean('amd_enabled')->default(false);
        });
        Schema::table('auto_dial_attempts', function (Blueprint $table): void {
            // The disposition label the system itself gave the call (an answering machine is never seen by an agent).
            $table->string('disposition', 100)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('auto_dial_attempts', fn (Blueprint $table) => $table->dropColumn('disposition'));
        Schema::table('campaign_dialer_settings', fn (Blueprint $table) => $table->dropColumn('amd_enabled'));
    }
};
