<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A sub-campaign points at its parent campaign in the same organization. Only one level is allowed;
 * the request validation enforces that, so existing campaigns simply keep a null parent.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('campaigns', function (Blueprint $table): void {
            $table->foreignId('parent_id')->nullable()->constrained('campaigns');
            $table->index(['organization_id', 'parent_id']);
        });
    }

    public function down(): void
    {
        Schema::table('campaigns', function (Blueprint $table): void {
            $table->dropIndex(['organization_id', 'parent_id']);
            $table->dropConstrainedForeignId('parent_id');
        });
    }
};
