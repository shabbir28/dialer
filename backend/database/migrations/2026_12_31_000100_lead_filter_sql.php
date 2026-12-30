<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('lead_filters', function (Blueprint $table): void {
            // VICIdial's Filter SQL; when it is set it is the filter (the older condition list is kept for filters made before).
            $table->text('sql')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('lead_filters', fn (Blueprint $table) => $table->dropColumn('sql'));
    }
};
