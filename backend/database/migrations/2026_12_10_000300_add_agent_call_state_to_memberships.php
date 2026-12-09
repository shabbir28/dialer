<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The softphone reports its call phase while a call is open so the realtime report can show the agent as in a call. */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('organization_memberships', function (Blueprint $table): void {
            $table->string('agent_call_state', 12)->nullable();
            $table->timestampTz('agent_call_state_at')->nullable();
            $table->timestampTz('agent_call_seen_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('organization_memberships', fn (Blueprint $table) => $table->dropColumn(['agent_call_state', 'agent_call_state_at', 'agent_call_seen_at']));
    }
};
