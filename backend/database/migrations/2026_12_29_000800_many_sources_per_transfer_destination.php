<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A transfer destination (a campaign or user group, such as Validators) may receive the transfers of several sources. Each source
 * still has one destination. This is a stored setting; it does not change any provider or dialplan state.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('campaign_transfer_routes', function (Blueprint $table): void {
            $table->dropUnique(['organization_id', 'target_campaign_id']);
            $table->index(['organization_id', 'target_campaign_id']);
        });
    }

    public function down(): void
    {
        Schema::table('campaign_transfer_routes', function (Blueprint $table): void {
            $table->dropIndex(['organization_id', 'target_campaign_id']);
            $table->unique(['organization_id', 'target_campaign_id']);
        });
    }
};
