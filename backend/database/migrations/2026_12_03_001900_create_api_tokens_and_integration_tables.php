<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('personal_access_tokens', function (Blueprint $table): void {
            $table->id();
            $table->morphs('tokenable');
            $table->foreignId('organization_id')->constrained('organizations');
            $table->string('name',100);
            $table->string('token',64)->unique();
            $table->text('abilities');
            $table->timestampTz('last_used_at')->nullable();
            $table->timestampTz('expires_at')->index();
            $table->timestampsTz();
        });
        Schema::create('integration_subscriptions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('organization_id')->constrained('organizations');
            $table->string('name',100);
            $table->text('signing_key');
            $table->timestampsTz();
            $table->unique(['organization_id','name']);
        });
        Schema::create('integration_deliveries', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('subscription_id')->constrained('integration_subscriptions');
            $table->foreignId('call_id')->constrained('call_records');
            $table->uuid('event_id')->unique();
            $table->string('state',24)->default('pending');
            $table->integer('attempts')->default(0);
            $table->timestampTz('delivered_at')->nullable();
            $table->timestampsTz();
            $table->unique(['subscription_id','call_id']);
        });
        Schema::create('integration_receipts', function (Blueprint $table): void {
            $table->uuid('event_id')->primary();
            $table->foreignId('subscription_id')->constrained('integration_subscriptions');
            $table->timestampTz('accepted_at');
        });
        Schema::create('integration_mappings', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('organization_id')->constrained('organizations');
            $table->string('name',100);
            $table->enum('direction',['import','export']);
            $table->jsonb('fields');
            $table->timestampsTz();
            $table->unique(['organization_id','name']);
        });
    }
    public function down(): void
    {
        foreach (['integration_mappings','integration_receipts','integration_deliveries','integration_subscriptions','personal_access_tokens'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
