<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Permitted calling window per state or region, in that region's own local time. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('state_call_times', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->string('state', 8);
            $table->string('name', 100);
            $table->string('zone', 64);
            $table->string('opens', 5);
            $table->string('closes', 5);
            $table->jsonb('days');
            $table->boolean('active')->default(true);
            $table->timestampTz('archived_at')->nullable();
            $table->timestampsTz();
        });
        DB::statement('create unique index state_call_times_active_state on state_call_times (organization_id, upper(state)) where archived_at is null');
    }

    public function down(): void
    {
        Schema::dropIfExists('state_call_times');
    }
};
