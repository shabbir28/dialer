<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // VICIdial's hopper (vicidial_hopper): the leads chosen ahead for a campaign, up to its Minimum Hopper Level. The auto dialer
        // takes its next numbers from here; a lead leaves the hopper when it is dialed or no longer qualifies.
        Schema::create('dial_hopper', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('campaign_id');
            $table->foreignId('lead_record_id')->constrained('lead_records')->cascadeOnDelete();
            $table->unsignedBigInteger('list_id');
            // S: a dial status, R: a recycled status (VICIdial's sources).
            $table->string('source', 1)->default('S');
            $table->timestampTz('created_at')->useCurrent();
            $table->unique(['campaign_id', 'lead_record_id']);
            $table->index(['organization_id', 'campaign_id', 'id']);
        });

        Schema::table('auto_dial_attempts', function (Blueprint $table): void {
            // The voice bot that took the customer first, when the campaign had one; and the bot's result for that call.
            $table->unsignedBigInteger('bot_id')->nullable();
            $table->timestampTz('bot_answered_at')->nullable();
            $table->timestampTz('handed_over_at')->nullable();
            $table->timestampTz('agent_answered_at')->nullable();
            $table->index(['bot_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::table('auto_dial_attempts', function (Blueprint $table): void {
            $table->dropIndex(['bot_id', 'created_at']);
            $table->dropColumn(['bot_id', 'bot_answered_at', 'handed_over_at', 'agent_answered_at']);
        });
        Schema::dropIfExists('dial_hopper');
    }
};
