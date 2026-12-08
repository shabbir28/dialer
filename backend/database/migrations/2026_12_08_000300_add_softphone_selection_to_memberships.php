<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('organization_memberships', function (Blueprint $table): void {
            $table->foreignId('softphone_profile_id')->nullable()->constrained('configuration_records')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('organization_memberships', fn (Blueprint $table) => $table->dropConstrainedForeignId('softphone_profile_id'));
    }
};
