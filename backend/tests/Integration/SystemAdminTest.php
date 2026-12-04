<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Modules\SystemAdmin\ServiceProbes;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Queue\Events\Looping;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;

final class SystemAdminTest extends WorkspaceTestCase
{
    public function test_private_metrics_redact_dependencies_and_emit_correlated_failure_alerts(): void
    {
        [$admin] = $this->member();
        $this->asMember($admin);
        $probes = $this->mock(ServiceProbes::class);
        $probes->shouldReceive("redisAvailable")->once()->andReturn(false);
        $probes->shouldReceive("reverbAvailable")->once()->andReturn(false);
        $failures = [];
        Log::listen(function (MessageLogged $event) use (&$failures) {
            if ($event->message === "system.health_alert") {
                $failures[] = $event->context;
            }
        });
        config(["queue.default" => "redis"]);
        Event::dispatch(new Looping("redis", "default"));
        $res = $this->getJson("/api/v1/system/metrics")
            ->assertOk()
            ->assertJsonPath("data.postgresql", "up")
            ->assertJsonPath("data.redis", "unavailable")
            ->assertJsonPath("data.reverb", "unavailable")
            ->assertJsonPath("data.worker", "recent")
            ->assertJsonMissingPath("data.host")
            ->assertJsonMissingPath("data.password");
        self::assertContains(["component" => "redis", "reason" => "unavailable"], $failures);
        self::assertContains(["component" => "reverb", "reason" => "unavailable"], $failures);
        self::assertSame($res->headers->get("X-Request-ID"), $res->json("meta.request_id"));
        [$operator] = $this->member("owner", "operator");
        $this->asMember($operator);
        $this->getJson("/api/v1/system/metrics")->assertForbidden();
        $this->getJson("/api/v1/system/settings")->assertForbidden();
    }

    public function test_allowlisted_settings_are_validated_versioned_and_audited(): void
    {
        [$admin] = $this->member();
        $this->asMember($admin);
        $state = $this->getJson("/api/v1/system/settings")
            ->assertOk()
            ->assertJsonMissingPath("data.connection")
            ->assertJsonPath("data.provider", "mock")
            ->json("data");
        $input = [
            "expected_revision" => $state["revision"],
            "failed_jobs_threshold" => 3,
            "heartbeat_window_seconds" => 90,
        ];
        $this->patchJson("/api/v1/system/settings", [
            ...$input,
            "DB_PASSWORD" => "synthetic-sensitive-marker",
        ])
            ->assertUnprocessable()
            ->assertDontSee("synthetic-sensitive-marker");
        $this->patchJson("/api/v1/system/settings", [
            ...$input,
            "heartbeat_window_seconds" => 0,
        ])->assertUnprocessable();
        $this->patchJson("/api/v1/system/settings", $input)
            ->assertOk()
            ->assertJsonPath("data.revision", $state["revision"] + 1);
        $this->patchJson("/api/v1/system/settings", $input)->assertConflict();
        self::assertTrue(
            DB::table("identity_audit_events")
                ->where("actor_id", $admin->id)
                ->where("action", "system.alert_settings_updated")
                ->exists(),
        );
        [$auditor] = $this->member("owner", "auditor");
        $this->asMember($auditor);
        $this->patchJson("/api/v1/system/settings", $input)->assertForbidden();
    }
}
