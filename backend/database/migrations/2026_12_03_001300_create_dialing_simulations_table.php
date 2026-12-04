<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create("dialing_simulations", function (Blueprint $t): void {
            $t->id();
            $t->foreignId("organization_id")->constrained();
            $t->foreignId("campaign_id")->constrained("campaigns");
            $t->unsignedBigInteger("call_id")->nullable();
            $t->foreign(["organization_id", "call_id"])
                ->references(["organization_id", "id"])
                ->on("call_records");
            $t->string("mode", 32);
            $t->string("outcome", 32);
            $t->jsonb("steps");
            $t->timestampTz("evaluated_at");
        });
    }
    public function down(): void
    {
        Schema::dropIfExists("dialing_simulations");
    }
};
