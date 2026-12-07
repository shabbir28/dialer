<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        // Every call-control request made with an API key is recorded here. Nothing is sent to a telephony provider.
        Schema::create('call_control_actions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('organization_id')->constrained();
            $table->unsignedBigInteger('call_id')->nullable();
            $table->string('operation', 40);
            $table->string('mode', 12)->default('simulation');
            $table->jsonb('parameters');
            $table->unsignedBigInteger('key_id')->nullable();
            $table->timestampTz('created_at');
            $table->index(['organization_id', 'created_at']);
            $table->index(['organization_id', 'call_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('call_control_actions');
    }
};
