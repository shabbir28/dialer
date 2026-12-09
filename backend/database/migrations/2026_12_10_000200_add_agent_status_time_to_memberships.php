<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** When a member's agent status (ready or paused) last changed. The realtime report shows the time spent in it. */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('organization_memberships', function (Blueprint $table): void {
            $table->timestampTz('agent_status_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('organization_memberships', fn (Blueprint $table) => $table->dropColumn('agent_status_at'));
    }
};
