<?php

declare(strict_types=1);

namespace App\Modules\SystemAdmin;

use App\Modules\Foundation\Http\ApiResponse;
use App\Modules\Identity\AuditTrail;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

final class SystemController
{
    public function settings(SystemRequest $r): JsonResponse
    {
        return ApiResponse::success(
            $r,
            $this->settingsView(DB::table("system_health_settings")->where("id", 1)->firstOrFail()),
        );
    }

    public function update(SystemRequest $r): JsonResponse
    {
        $result = DB::transaction(function () use ($r) {
            $query = DB::table("system_health_settings")->where("id", 1);
            $current = $query->lockForUpdate()->firstOrFail();
            abort_unless($current->revision === $r->integer("expected_revision"), 409);
            $query->update([
                "revision" => $current->revision + 1,
                "failed_jobs_threshold" => $r->integer("failed_jobs_threshold"),
                "heartbeat_window_seconds" => $r->integer("heartbeat_window_seconds"),
            ]);
            AuditTrail::record($r, "system.alert_settings_updated", "platform", 1);
            return $this->settingsView(DB::table("system_health_settings")->where("id", 1)->firstOrFail());
        });
        return ApiResponse::success($r, $result);
    }

    private function settingsView(object $row): array
    {
        return [
            "revision" => $row->revision,
            "failed_jobs_threshold" => $row->failed_jobs_threshold,
            "heartbeat_window_seconds" => $row->heartbeat_window_seconds,
            "provider" => "mock",
            "cache_driver" => config("cache.default"),
            "queue_driver" => config("queue.default"),
            "application_debug" => false,
        ];
    }

    public function metrics(SystemRequest $r, ServiceProbes $probes): JsonResponse
    {
        $alerts = [];
        $failed = null;
        $latency = null;
        $worker = config("queue.default") === "sync" ? "synchronous" : "unobserved";
        $start = hrtime(true);
        try {
            $settings = DB::table("system_health_settings")->where("id", 1)->firstOrFail();
            $failed = DB::table("failed_jobs")->count();
            $latency = (int) round((hrtime(true) - $start) / 1000000);
            if ($worker !== "synchronous") {
                $stamp = DB::table("system_worker_heartbeats")
                    ->where("connection", "redis")
                    ->value("observed_at");
                if ($stamp !== null) {
                    $worker = Carbon::parse($stamp)->gte(
                        now()->subSeconds($settings->heartbeat_window_seconds),
                    )
                        ? "recent"
                        : "stale";
                }
            }
            $postgres = "up";
            if ($failed >= $settings->failed_jobs_threshold) {
                $alerts[] = ["component" => "queue", "reason" => "failed_jobs_threshold"];
            }
        } catch (Throwable) {
            $postgres = "unavailable";
        }
        $redis = $probes->redisAvailable() ? "up" : "unavailable";
        $reverb = $probes->reverbAvailable() ? "up" : "unavailable";
        foreach (
            ["postgresql" => $postgres, "redis" => $redis, "reverb" => $reverb, "worker" => $worker]
            as $component => $state
        ) {
            if (in_array($state, ["unavailable", "unobserved", "stale"], true)) {
                $alerts[] = ["component" => $component, "reason" => $state];
            }
        }
        foreach ($alerts as $alert) {
            Log::warning("system.health_alert", $alert);
        }
        return ApiResponse::success($r, [
            "observed_at" => now()->utc()->toISOString(),
            "postgresql" => $postgres,
            "redis" => $redis,
            "reverb" => $reverb,
            "worker" => $worker,
            "failed_jobs" => $failed,
            "postgresql_latency_ms" => $latency,
            "alerts" => $alerts,
        ]);
    }
}
