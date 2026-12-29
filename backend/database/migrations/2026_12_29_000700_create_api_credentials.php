<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** API users for the VICIdial-style Agent and Non-Agent APIs: a username and password (stored hashed), a level, named permissions and an optional IP allow-list. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('api_credentials', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('organization_id')->constrained('organizations');
            $table->string('username', 20)->unique();
            $table->string('password_hash', 255);
            $table->string('description', 120)->nullable();
            $table->unsignedSmallInteger('user_level')->default(7);
            $table->jsonb('permissions')->default('[]');
            $table->jsonb('allowed_ips')->default('[]');
            $table->boolean('active')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('last_used_at')->nullable();
            $table->timestampsTz();
            $table->index(['organization_id', 'active']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('api_credentials');
    }
};
