<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('lead_recycle_rules', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->string('status', 24);
            $table->unsignedInteger('delay_minutes');
            $table->unsignedSmallInteger('max_attempts');
            $table->boolean('active')->default(true);
            $table->timestampTz('archived_at')->nullable();
            $table->timestampsTz();
        });
        DB::statement('create unique index lead_recycle_rules_active_status on lead_recycle_rules (organization_id, status) where archived_at is null');
    }

    public function down(): void
    {
        Schema::dropIfExists('lead_recycle_rules');
    }
};
