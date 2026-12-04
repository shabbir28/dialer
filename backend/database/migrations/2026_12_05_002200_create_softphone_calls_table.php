<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        // Rehearsal records only. They are never native telephony observations and stay out of call history reports.
        Schema::create('softphone_calls', function (Blueprint $t): void {
            $t->id(); $t->foreignId('organization_id')->constrained(); $t->foreignId('user_id')->constrained('users');
            $t->uuid('client_ref'); $t->string('direction', 8); $t->string('number', 36); $t->string('extension', 36)->nullable();
            $t->string('outcome', 12); $t->unsignedInteger('duration_seconds'); $t->string('disposition', 24)->nullable();
            $t->string('notes', 500)->nullable(); $t->string('transferred_to', 36)->nullable();
            $t->timestampTz('started_at'); $t->timestampTz('created_at');
            $t->unique(['organization_id', 'user_id', 'client_ref']); $t->index(['organization_id', 'user_id', 'id']);
        });
    }
};
