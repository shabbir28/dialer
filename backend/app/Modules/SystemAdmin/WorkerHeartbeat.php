<?php

declare(strict_types=1);

namespace App\Modules\SystemAdmin;

use Illuminate\Queue\Events\Looping;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

final class WorkerHeartbeat
{
    private int $previous = 0;

    public function observe(Looping $event): void
    {
        if ($event->connectionName !== "redis" || time() - $this->previous < 10) {
            return;
        }
        $this->previous = time();
        try {
            DB::table("system_worker_heartbeats")->upsert(
                [["connection" => "redis", "observed_at" => now()]],
                ["connection"],
                ["observed_at"],
            );
        } catch (Throwable) {
            Log::warning("system.health_alert", [
                "component" => "worker",
                "reason" => "heartbeat_write_unavailable",
            ]);
        }
    }
}
