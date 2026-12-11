<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** When a callback was set, for Scheduled Callbacks Hours Block. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('requested_callbacks', function (Blueprint $table): void {
            $table->timestampTz('set_at')->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::table('requested_callbacks', function (Blueprint $table): void {
            $table->dropColumn('set_at');
        });
    }
};
