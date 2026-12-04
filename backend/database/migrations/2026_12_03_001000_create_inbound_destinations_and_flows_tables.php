<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create("inbound_destinations", function (Blueprint $table): void {
            $table->id();
            $table->foreignId("organization_id")->constrained();
            $table->string("code", 48);
            $table->string("name", 100);
            $table->enum("kind", ["did", "queue"]);
            $table->enum("status", ["draft", "approved"])->default("draft");
            $table->foreignId("approved_by")->nullable()->constrained("users");
            $table->unique(["organization_id", "id"]);
            $table->unique(["organization_id", "code"]);
        });
        Schema::create("inbound_flows", function (Blueprint $table): void {
            $table->id();
            $table->foreignId("organization_id")->constrained();
            $table->unsignedBigInteger("did_id");
            $table
                ->foreign(["organization_id", "did_id"])
                ->references(["organization_id", "id"])
                ->on("inbound_destinations");
            $table->string("name", 100);
            $table->jsonb("graph");
            $table->unsignedInteger("version");
        });
    }
    public function down(): void
    {
        Schema::dropIfExists("inbound_flows");
        Schema::dropIfExists("inbound_destinations");
    }
};
