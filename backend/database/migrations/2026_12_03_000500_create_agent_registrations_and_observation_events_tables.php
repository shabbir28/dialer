<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create("agent_registrations", function (Blueprint $table): void {
            $table->id();
            $table->foreignId("organization_id")->constrained();
            $table->string("name", 100);
            $table->string("provider_id", 120);
            $table->string("state", 20)->default("unknown");
            $table->timestampTz("observed_at", 6)->nullable();
            $table->softDeletesTz();
            $table->unique(["organization_id", "provider_id"]);
        });
        Schema::create("agent_observation_events", function (Blueprint $table): void {
            $table->foreignId("agent_id")->constrained("agent_registrations");
            $table->string("event_id", 120);
            $table->string("state", 20);
            $table->timestampTz("observed_at", 6);
            $table->primary(["agent_id", "event_id"]);
        });
    }
    public function down(): void
    {
        Schema::dropIfExists("agent_observation_events");
        Schema::dropIfExists("agent_registrations");
    }
};
