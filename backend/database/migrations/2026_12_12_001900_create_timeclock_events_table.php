<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** VICIdial's timeclock: a user clocks in and out; the hours come from the pairs of events. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('timeclock_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('organization_id')->constrained('organizations');
            $table->foreignId('user_id')->constrained('users');
            $table->string('event', 6);
            $table->timestampTz('event_at');
            $table->string('ip_address', 45)->nullable();
            $table->index(['organization_id', 'user_id', 'event_at']);
        });
        DB::statement("alter table timeclock_events add constraint timeclock_events_event_check check (event in ('login','logout'))");
    }

    public function down(): void
    {
        Schema::dropIfExists('timeclock_events');
    }
};
