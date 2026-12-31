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
            // When the Answering Machine Message started on this call's machine (Voicemail Message Daily Limit counts these).
            $table->timestampTz('amd_message_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('auto_dial_attempts', fn (Blueprint $table) => $table->dropColumn('amd_message_at'));
    }
};
