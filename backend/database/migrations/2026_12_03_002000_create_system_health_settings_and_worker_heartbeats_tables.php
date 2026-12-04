<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create("system_health_settings", function (Blueprint $t): void {
            $t->integer("id")->primary();
            $t->unsignedInteger("revision");
            $t->unsignedInteger("failed_jobs_threshold");
            $t->unsignedInteger("heartbeat_window_seconds");
        });
        DB::table("system_health_settings")->insert([
            "id" => 1,
            "revision" => 1,
            "failed_jobs_threshold" => 1,
            "heartbeat_window_seconds" => 120,
        ]);
        Schema::create("system_worker_heartbeats", function (Blueprint $t): void {
            $t->string("connection", 20)->primary();
            $t->timestampTz("observed_at");
        });
    }
    public function down(): void
    {
        Schema::dropIfExists("system_worker_heartbeats");
        Schema::dropIfExists("system_health_settings");
    }
};
