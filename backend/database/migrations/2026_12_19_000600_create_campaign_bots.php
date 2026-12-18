<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Which bot takes the answered calls of one campaign or group. No row: the bot of the whole campaign (as before). A row without a bot: no bot for that group.
        Schema::create('campaign_bots', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignId('campaign_id')->constrained()->cascadeOnDelete();
            $table->foreignId('bot_id')->nullable()->constrained('voice_bots')->cascadeOnDelete();
            $table->timestampsTz();
            $table->unique('campaign_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('campaign_bots');
    }
};
