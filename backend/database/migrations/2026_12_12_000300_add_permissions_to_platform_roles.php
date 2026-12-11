<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        // Extra permissions on top of the Softphone every custom role has. Existing roles stay Softphone only.
        Schema::table('identity_platform_roles', function (Blueprint $table): void {
            $table->text('permissions')->default('[]');
        });
    }

    public function down(): void
    {
        Schema::table('identity_platform_roles', function (Blueprint $table): void {
            $table->dropColumn('permissions');
        });
    }
};
