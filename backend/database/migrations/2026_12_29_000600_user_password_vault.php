<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The password an administrator set for a person, kept encrypted (with the application key) so a Super Admin can read it back
 * after confirming their own password. Sign-in still uses the one-way hash in `password`; people who set their own password
 * later are not affected, and accounts created before this column have nothing stored until their password is set again.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->text('password_vault')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn('password_vault');
        });
    }
};
