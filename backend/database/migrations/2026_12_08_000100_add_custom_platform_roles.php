<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('identity_platform_roles', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 80);
            $table->string('name_key', 80)->unique();
            $table->timestampsTz();
        });
        Schema::table('users', function (Blueprint $table): void {
            $table->foreignId('platform_role_id')->nullable()->index()->constrained('identity_platform_roles')->restrictOnDelete();
        });
        // The previous application treats the custom marker as unprivileged during a code rollback.
        DB::statement("ALTER TABLE users DROP CONSTRAINT users_platform_role_check,
            ADD CONSTRAINT users_platform_role_check CHECK (
                (platform_role IN ('admin', 'auditor', 'operator') AND platform_role_id IS NULL)
                OR (platform_role = 'custom' AND platform_role_id IS NOT NULL)
            )");
    }

    public function down(): void
    {
        if (DB::table('users')->where('platform_role', 'custom')->exists()) {
            throw new RuntimeException('Reassign custom-role accounts before rolling back this migration.');
        }
        DB::statement("ALTER TABLE users DROP CONSTRAINT users_platform_role_check,
            ADD CONSTRAINT users_platform_role_check CHECK (platform_role IN ('admin', 'auditor', 'operator'))");
        Schema::table('users', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('platform_role_id');
        });
        Schema::dropIfExists('identity_platform_roles');
    }
};
