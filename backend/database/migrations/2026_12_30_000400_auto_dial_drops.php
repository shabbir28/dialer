<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('auto_dial_attempts', function (Blueprint $table): void {
            // The customer answered and left the queue before any agent took the call (VICIdial's DROP): the drop rate counts these.
            $table->timestampTz('dropped_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('auto_dial_attempts', fn (Blueprint $table) => $table->dropColumn('dropped_at'));
    }
};
