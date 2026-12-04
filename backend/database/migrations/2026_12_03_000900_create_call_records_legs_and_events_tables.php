<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create("call_records", function (Blueprint $table): void {
            $table->id();
            $table->foreignId("organization_id")->constrained();
            $table->string("correlation_id", 120);
            $table->string("state", 16)->default("incomplete");
            $table->timestampTz("started_at")->nullable();
            $table->timestampTz("ended_at")->nullable();
            $table->timestampTz("last_event_at");
            $table->unsignedInteger("leg_count")->default(0);
            $table->boolean("has_gaps")->default(true);
            $table->unique(["organization_id", "correlation_id"]);
            $table->unique(["organization_id", "id"]);
            $table->index(["organization_id", "last_event_at", "id"]);
        });
        Schema::create("call_legs", function (Blueprint $table): void {
            $table->foreignId("call_id")->constrained("call_records");
            $table->string("leg_ref", 120);
            $table->string("state", 16);
            $table->timestampTz("started_at")->nullable();
            $table->timestampTz("answered_at")->nullable();
            $table->timestampTz("ended_at")->nullable();
            $table->primary(["call_id", "leg_ref"]);
        });
        Schema::create("call_events", function (Blueprint $table): void {
            $table->foreignId("organization_id")->constrained();
            $table->unsignedBigInteger("call_id");
            $table
                ->foreign(["organization_id", "call_id"])
                ->references(["organization_id", "id"])
                ->on("call_records");
            $table->string("event_id", 120);
            $table->string("leg_ref", 120);
            $table->string("kind", 16);
            $table->timestampTz("observed_at");
            $table->primary(["organization_id", "event_id"]);
            $table->index(["call_id", "observed_at", "event_id"]);
        });
    }
    public function down(): void
    {
        Schema::dropIfExists("call_events");
        Schema::dropIfExists("call_legs");
        Schema::dropIfExists("call_records");
    }
};
