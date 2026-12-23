<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Why a call leg did not connect, as the call server reports it: the dial result, the hangup cause (Q.850), when the far
 * end said it was ringing or sent early media, and when that leg asked to hang up. Recent call errors are explained from these.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('call_legs', function (Blueprint $table): void {
            $table->string('dial_status', 16)->nullable();
            $table->smallInteger('hangup_cause')->nullable();
            $table->string('hangup_cause_text', 64)->nullable();
            $table->timestampTz('ringing_at')->nullable();
            $table->timestampTz('progress_at')->nullable();
            $table->timestampTz('hangup_requested_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('call_legs', function (Blueprint $table): void {
            $table->dropColumn(['dial_status', 'hangup_cause', 'hangup_cause_text', 'ringing_at', 'progress_at', 'hangup_requested_at']);
        });
    }
};
