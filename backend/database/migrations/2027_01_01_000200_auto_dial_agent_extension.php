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
            // The extension of the agent who took the answered customer (Next Agent Call: fewest calls today, oldest call start).
            $table->string('agent_extension', 8)->nullable();
            $table->index(['organization_id', 'agent_extension', 'agent_answered_at']);
        });
    }

    public function down(): void
    {
        Schema::table('auto_dial_attempts', function (Blueprint $table): void {
            $table->dropIndex(['organization_id', 'agent_extension', 'agent_answered_at']);
            $table->dropColumn('agent_extension');
        });
    }
};
