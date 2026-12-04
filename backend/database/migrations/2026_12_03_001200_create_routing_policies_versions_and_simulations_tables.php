<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create("routing_policies", function (Blueprint $t): void {
            $t->id();
            $t->foreignId("organization_id")->constrained();
            $t->string("name", 100);
            $t->unsignedInteger("current_version");
            $t->unique(["organization_id", "name"]);
            $t->unique(["organization_id", "id"]);
        });
        Schema::create("routing_policy_versions", function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger("organization_id");
            $t->unsignedBigInteger("policy_id");
            $t->foreign(["organization_id", "policy_id"])
                ->references(["organization_id", "id"])
                ->on("routing_policies");
            $t->unsignedInteger("version");
            $t->unique(["policy_id", "version"]);
            foreach (["primary_queue_id", "fallback_queue_id"] as $key) {
                $column = $t->unsignedBigInteger($key);
                if ($key === "fallback_queue_id") {
                    $column->nullable();
                }
                $t->foreign(["organization_id", $key])
                    ->references(["organization_id", "id"])
                    ->on("inbound_destinations");
            }
            $t->foreignId("carrier_asset_id")->nullable()->constrained("carrier_assets");
        });
        Schema::create("routing_simulations", function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger("policy_id");
            $t->unsignedInteger("version");
            $t->foreign(["policy_id", "version"])
                ->references(["policy_id", "version"])
                ->on("routing_policy_versions");
            $t->string("scenario", 16);
            $t->string("direction", 12);
            $t->string("decision", 12);
            $t->foreignId("destination_id")->nullable()->constrained("inbound_destinations");
            $t->string("reason", 100);
            $t->timestampTz("evaluated_at");
        });
    }
    public function down(): void
    {
        Schema::dropIfExists("routing_simulations");
        Schema::dropIfExists("routing_policy_versions");
        Schema::dropIfExists("routing_policies");
    }
};
