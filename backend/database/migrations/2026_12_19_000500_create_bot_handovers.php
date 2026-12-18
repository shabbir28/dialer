<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Which bot sent a customer to the agents, so Monitoring can show it beside the agent who took the call.
        Schema::create('bot_handovers', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignId('bot_id')->nullable()->constrained('voice_bots')->nullOnDelete();
            $table->string('bot_name', 60);
            $table->unsignedBigInteger('call_id')->nullable();
            $table->string('customer_tail', 10);
            $table->timestampTz('created_at');
            $table->index(['organization_id', 'customer_tail', 'created_at']);
            $table->index(['organization_id', 'call_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bot_handovers');
    }
};
