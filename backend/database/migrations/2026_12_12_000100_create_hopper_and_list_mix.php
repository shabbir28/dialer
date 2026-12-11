<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('hopper_settings', function (Blueprint $table): void {
            $table->foreignId('organization_id')->primary()->constrained()->cascadeOnDelete();
            $table->boolean('enabled')->default(false);
            $table->unsignedSmallInteger('size')->default(100);
            $table->timestampTz('filled_at')->nullable();
            $table->timestampsTz();
        });
        Schema::create('lead_hopper_entries', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('lead_id');
            $table->unsignedBigInteger('list_id');
            $table->unsignedInteger('seq');
            $table->timestampTz('loaded_at');
            $table->unique(['organization_id', 'seq']);
        });
        Schema::create('list_mix_entries', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('list_id');
            $table->unsignedSmallInteger('weight');
            $table->timestampsTz();
            $table->unique(['organization_id', 'list_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('list_mix_entries');
        Schema::dropIfExists('lead_hopper_entries');
        Schema::dropIfExists('hopper_settings');
    }
};
