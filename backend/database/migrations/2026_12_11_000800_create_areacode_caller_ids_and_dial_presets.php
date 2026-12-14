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
        Schema::create('areacode_caller_ids', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->string('areacode', 3);
            $table->string('caller_id', 15);
            $table->boolean('active')->default(true);
            $table->timestampTz('archived_at')->nullable();
            $table->timestampsTz();
        });
        DB::statement('create unique index areacode_caller_ids_active on areacode_caller_ids (organization_id, areacode) where archived_at is null');
        Schema::create('dial_presets', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->string('name', 60);
            $table->string('number', 15);
            $table->boolean('active')->default(true);
            $table->timestampTz('archived_at')->nullable();
            $table->timestampsTz();
        });
        DB::statement('create unique index dial_presets_active_name on dial_presets (organization_id, lower(name)) where archived_at is null');
    }

    public function down(): void
    {
        Schema::dropIfExists('dial_presets');
        Schema::dropIfExists('areacode_caller_ids');
    }
};
