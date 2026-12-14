<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The server-side auto dialer keeps one row per call it places (so a lead is not hammered and the number of calls in flight
 * is known), and the web phone reports whether its agent is in Active or Manual mode so the dialer knows who is ready.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::create('auto_dial_attempts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('campaign_id');
            $table->unsignedBigInteger('lead_record_id')->nullable();
            $table->string('number', 16);
            $table->string('provider_ref', 80)->nullable();
            $table->string('outcome', 16)->default('placed');
            $table->timestampTz('created_at')->useCurrent();
            $table->index(['organization_id', 'campaign_id', 'created_at']);
            $table->index(['organization_id', 'number', 'created_at']);
        });
        Schema::table('organization_memberships', function (Blueprint $table): void {
            $table->string('agent_mode', 8)->nullable();
            $table->timestampTz('agent_mode_seen_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('organization_memberships', fn (Blueprint $table) => $table->dropColumn(['agent_mode', 'agent_mode_seen_at']));
        Schema::dropIfExists('auto_dial_attempts');
    }
};
