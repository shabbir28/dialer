<?php

declare(strict_types=1);

namespace Tests\Integration;

final class AgentRegistryTest extends WorkspaceTestCase
{
    public function test_mapping_replay_unknown_offline_transitions_and_outdated_events(): void
    {
        [$actor, $org] = $this->member();
        $this->asMember($actor);
        $base = "/api/v1/organizations/{$org->id}/agents";
        $entry = ["name" => "Training one", "provider_id" => "mock:{$org->id}:operator-01"];
        $id = $this->postJson($base, $entry)
            ->assertCreated()
            ->assertJsonPath("data.state", "connected")
            ->json("data.id");
        $this->getJson("$base/$id")->assertOk()->assertJsonPath("data.id", $id)
            ->assertJsonPath("data.state", "connected");
        $this->postJson($base, $entry)->assertConflict();
        $this->postJson($base, ["name" => "Unknown mapping", "provider_id" => "mock:{$org->id}:unmapped"])
            ->assertCreated()
            ->assertJsonPath("data.state", "unknown")
            ->assertJsonPath("data.observed_at", null);
        $this->postJson($base, ["name" => "Offline mapping", "provider_id" => "mock:{$org->id}:operator-02"])
            ->assertCreated()
            ->assertJsonPath("data.state", "offline");
        $this->postJson("$base/$id/replay")
            ->assertOk()
            ->assertJsonPath("data.outcome", "duplicate");
        $sample = ["event_id" => "sim-wrap", "observed_at" => "2026-12-01T09:31:00Z", "state" => "wrap_up"];
        $this->postJson("$base/$id/simulations", [...$sample, "state" => "available"])->assertUnprocessable();
        $this->postJson("$base/$id/simulations", $sample)
            ->assertOk()
            ->assertJsonPath("data.agent.state", "wrap_up");
        $this->postJson("$base/$id/simulations", $sample)
            ->assertOk()
            ->assertJsonPath("data.outcome", "duplicate");
        $this->postJson("$base/$id/simulations", [...$sample, "state" => "paused"])->assertConflict();
        $this->postJson("$base/$id/simulations", [
            ...$sample,
            "event_id" => "older",
            "observed_at" => "2026-12-01T08:00:00Z",
            "state" => "offline",
        ])
            ->assertOk()
            ->assertJsonPath("data.outcome", "stale")
            ->assertJsonPath("data.agent.state", "wrap_up");
        $this->getJson($base . "?per_page=2")
            ->assertOk()
            ->assertJsonCount(2, "data")
            ->assertJsonPath("meta.total", 3);
        $this->patchJson("$base/$id", ["name" => "Renamed"])
            ->assertOk()
            ->assertJsonPath("data.name", "Renamed");
        $this->deleteJson("$base/$id")->assertOk();
        $this->getJson("$base/$id")->assertNotFound();
    }

    public function test_actor_scope_and_input_validation(): void
    {
        [$actor, $scope] = $this->member();
        [$viewer, $other] = $this->member("viewer", "operator");
        $this->asMember($viewer);
        $this->getJson("/api/v1/organizations/{$scope->id}/agents")->assertNotFound();
        $this->postJson("/api/v1/organizations/{$other->id}/agents", [
            "name" => "Test",
            "provider_id" => "mock:{$other->id}:operator-01",
        ])->assertForbidden();
        $this->asMember($actor);
        $this->postJson("/api/v1/organizations/{$scope->id}/agents", [
            "name" => "Test",
            "provider_id" => "mock:{$other->id}:operator-01",
        ])->assertUnprocessable();
    }
}
