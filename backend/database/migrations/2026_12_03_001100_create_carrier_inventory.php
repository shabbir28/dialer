<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('carrier_assets', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('organization_id')->constrained('organizations');
            $table->string('code', 48);
            $table->string('name', 100);
            $table->enum('kind', ['server', 'endpoint', 'carrier']);
            $table->string('provider_key', 64)->nullable();
            $table->string('secret_reference')->nullable();
            $table->integer('current_version')->default(0);
            $table->timestampTz('archived_at')->nullable();
            $table->timestampsTz();
            $table->unique(['organization_id', 'code']);
            $table->unique(['organization_id', 'provider_key']);
        });
        Schema::create('carrier_configuration_versions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('registry_id')->constrained('carrier_assets');
            $table->integer('version');
            $table->integer('base_version');
            $table->enum('desired_state', ['online', 'maintenance', 'offline']);
            $table->string('rollback_plan', 320);
            $table->enum('review_state', ['draft', 'approved', 'published'])->default('draft');
            $table->foreignId('author_id')->constrained('users');
            $table->foreignId('reviewer_id')->nullable()->constrained('users');
            $table->timestampTz('approved_at')->nullable();
            $table->timestampTz('published_at')->nullable();
            $table->timestampsTz();
            $table->unique(['registry_id', 'version']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('carrier_configuration_versions');
        Schema::dropIfExists('carrier_assets');
    }
};
