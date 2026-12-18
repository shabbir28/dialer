<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Dialer settings of a whole campaign: dial level (how many calls ring together), dial timeout (ring seconds) and who may be dialed.
        Schema::create('campaign_dialer_settings', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignId('campaign_id')->constrained('campaigns')->cascadeOnDelete();
            $table->unsignedSmallInteger('dial_level')->default(1);
            $table->unsignedSmallInteger('dial_timeout')->default(37);
            $table->jsonb('time_zones')->default('[]');
            $table->jsonb('states')->default('[]');
            $table->timestampsTz();
            $table->unique(['organization_id', 'campaign_id']);
        });
        // The ring time each call was given, so the monitor and the dialer know when a call has rung out.
        Schema::table('auto_dial_attempts', function (Blueprint $table): void {
            $table->unsignedSmallInteger('ring_seconds')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('auto_dial_attempts', function (Blueprint $table): void {
            $table->dropColumn('ring_seconds');
        });
        Schema::dropIfExists('campaign_dialer_settings');
    }
};
