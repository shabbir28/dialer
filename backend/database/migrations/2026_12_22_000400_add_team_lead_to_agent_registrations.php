<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The Team Lead an agent reports to, chosen on Manage Agents or when the agent is created. */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('agent_registrations', function (Blueprint $table): void {
            $table->foreignId('team_lead_id')->nullable()->constrained('users');
        });
    }

    public function down(): void
    {
        Schema::table('agent_registrations', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('team_lead_id');
        });
    }
};
