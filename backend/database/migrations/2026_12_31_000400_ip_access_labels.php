<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ip_access_policies', function (Blueprint $table): void {
            // A short note per allowed address (office, VPN, a partner's API server...), keyed by the address.
            $table->jsonb('labels')->default('{}');
        });
    }

    public function down(): void
    {
        Schema::table('ip_access_policies', fn (Blueprint $table) => $table->dropColumn('labels'));
    }
};
