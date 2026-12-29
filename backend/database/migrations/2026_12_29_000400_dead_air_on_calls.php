<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Dead air: a connected call where the customer never says anything. The call server watches the customer's audio
 * (TALK_DETECT); the call tracker keeps when the customer was last heard and when the dialplan armed the watch in the cache,
 * and here when the call was marked as dead air.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('call_records', function (Blueprint $table): void {
            $table->timestampTz('dead_air_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('call_records', function (Blueprint $table): void {
            $table->dropColumn('dead_air_at');
        });
    }
};
