<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** VICIdial's campaign DNC lists: a number can also be listed for one campaign only (campaign_id), next to the internal list (campaign_id null). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('dnc_numbers', function ($table): void {
            $table->foreignId('campaign_id')->nullable()->after('organization_id')->constrained('campaigns')->cascadeOnDelete();
            $table->dropUnique(['organization_id', 'phone']);
        });
        DB::statement('create unique index dnc_numbers_internal_unique on dnc_numbers (organization_id, phone) where campaign_id is null');
        DB::statement('create unique index dnc_numbers_campaign_unique on dnc_numbers (organization_id, campaign_id, phone) where campaign_id is not null');
    }

    public function down(): void
    {
        DB::table('dnc_numbers')->whereNotNull('campaign_id')->delete();
        DB::statement('drop index dnc_numbers_internal_unique');
        DB::statement('drop index dnc_numbers_campaign_unique');
        Schema::table('dnc_numbers', function ($table): void {
            $table->dropConstrainedForeignId('campaign_id');
            $table->unique(['organization_id', 'phone']);
        });
    }
};
