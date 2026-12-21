<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // How the bot works: auto_dial (the dialer's answered calls go to it first), outbound_transfer (an agent sends the customer of an
        // outbound call to it) or inbound (the bot calls in on its own; the dialer never sends it calls).
        Schema::table('voice_bots', function (Blueprint $table): void {
            $table->string('mode', 20)->default('auto_dial');
        });
    }

    public function down(): void
    {
        Schema::table('voice_bots', function (Blueprint $table): void {
            $table->dropColumn('mode');
        });
    }
};
