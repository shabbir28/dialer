<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('auto_dial_attempts', function (Blueprint $table): void {
            // When the customer's line of an answered call hung up. Until then the call still uses one of the campaign's lines
            // (waiting, with an agent or with the bot), as VICIdial counts its LIVE/XFER/CLOSER calls.
            $table->timestampTz('ended_at')->nullable();
        });
        // Calls answered before this was kept are long over.
        DB::table('auto_dial_attempts')->where('outcome', 'answered')->update(['ended_at' => DB::raw('created_at')]);
    }

    public function down(): void
    {
        Schema::table('auto_dial_attempts', fn (Blueprint $table) => $table->dropColumn('ended_at'));
    }
};
