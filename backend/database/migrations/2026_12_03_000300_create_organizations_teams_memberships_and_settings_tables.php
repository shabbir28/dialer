<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create("organizations", function (Blueprint $table): void {
            $table->id();
            $table->string("name", 100);
            $table->softDeletesTz();
        });
        Schema::create("organization_branches", function (Blueprint $table): void {
            $table->id();
            $table->foreignId("organization_id")->constrained()->cascadeOnDelete();
            $table->string("name", 100);
            $table->unique(["organization_id", "name"]);
            $table->unique(["organization_id", "id"]);
        });
        Schema::create("organization_teams", function (Blueprint $table): void {
            $table->id();
            $table->foreignId("organization_id")->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger("branch_id");
            $table->string("name", 100);
            $table
                ->foreign(["organization_id", "branch_id"])
                ->references(["organization_id", "id"])
                ->on("organization_branches");
            $table->unique(["organization_id", "branch_id", "name"]);
            $table->unique(["organization_id", "id"]);
        });
        Schema::create("organization_memberships", function (Blueprint $table): void {
            $table->foreignId("organization_id")->constrained()->cascadeOnDelete();
            $table->foreignId("user_id")->constrained();
            $table->string("role", 16);
            $table->unsignedBigInteger("team_id")->nullable();
            $table
                ->foreign(["organization_id", "team_id"])
                ->references(["organization_id", "id"])
                ->on("organization_teams");
            $table->primary(["organization_id", "user_id"]);
            $table->index(["user_id", "organization_id"]);
        });
        \Illuminate\Support\Facades\DB::statement(
            "ALTER TABLE organization_memberships ADD CHECK (role IN ('owner', 'manager', 'viewer'))",
        );
        Schema::create("organization_settings_versions", function (Blueprint $table): void {
            $table->foreignId("organization_id")->constrained()->cascadeOnDelete();
            $table->unsignedInteger("version");
            $table->string("timezone", 64);
            $table->string("week_start", 8);
            $table->timestampTz("changed_at");
            $table->primary(["organization_id", "version"]);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists("organization_settings_versions");
        Schema::dropIfExists("organization_memberships");
        Schema::dropIfExists("organization_teams");
        Schema::dropIfExists("organization_branches");
        Schema::dropIfExists("organizations");
    }
};
