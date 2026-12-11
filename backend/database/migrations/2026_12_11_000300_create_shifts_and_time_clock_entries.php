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
        Schema::create('shifts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->string('name', 100);
            $table->jsonb('days');
            $table->string('starts', 5);
            $table->string('ends', 5);
            $table->string('zone', 64);
            $table->jsonb('team_ids')->default('[]');
            $table->timestampTz('archived_at')->nullable();
            $table->timestampsTz();
            $table->index(['organization_id', 'archived_at']);
        });
        DB::statement('create unique index shifts_active_name_unique on shifts (organization_id, lower(name)) where archived_at is null');

        Schema::create('time_clock_entries', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained();
            $table->timestampTz('clocked_in_at');
            $table->timestampTz('clocked_out_at')->nullable();
            $table->timestampsTz();
            $table->index(['organization_id', 'clocked_in_at']);
            $table->index(['organization_id', 'user_id', 'clocked_in_at']);
        });
        // A member can have only one open clock-in per organization.
        DB::statement('create unique index time_clock_one_open on time_clock_entries (organization_id, user_id) where clocked_out_at is null');
        DB::statement('alter table time_clock_entries add constraint time_clock_order check (clocked_out_at is null or clocked_out_at >= clocked_in_at)');
    }

    public function down(): void
    {
        Schema::dropIfExists('time_clock_entries');
        Schema::dropIfExists('shifts');
    }
};
