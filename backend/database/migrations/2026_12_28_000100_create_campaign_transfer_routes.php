<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Where the calls of a campaign (or user group) are transferred to: one destination per source, and a destination
 * serves one source only. This is a stored setting; it does not change any provider or dialplan state.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::create('campaign_transfer_routes', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('organization_id')->constrained('organizations');
            $table->foreignId('source_campaign_id')->constrained('campaigns');
            $table->foreignId('target_campaign_id')->constrained('campaigns');
            $table->foreignId('created_by')->nullable()->constrained('users');
            $table->timestampsTz();
            $table->unique(['organization_id', 'source_campaign_id']);
            $table->unique(['organization_id', 'target_campaign_id']);
        });
        DB::statement('ALTER TABLE campaign_transfer_routes ADD CONSTRAINT campaign_transfer_routes_distinct CHECK (source_campaign_id <> target_campaign_id)');
    }

    public function down(): void
    {
        Schema::dropIfExists('campaign_transfer_routes');
    }
};
