<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Modules\Provider\ProviderRead;

final class CallHistoryTest extends WorkspaceTestCase
{
    public function test_multi_leg_history_and_repeatable_late_gap_recovery(): void
    {
        [$actor, $org] = $this->member();
        $this->asMember($actor);
        $base = "/api/v1/organizations/{$org->id}/calls";
        $this->postJson("$base/fixture-replays", ["scenario" => "complete"])
            ->assertOk()
            ->assertJsonPath("data.inserted", 5)
            ->assertJsonPath("data.duplicates", 1);
        $this->postJson("$base/fixture-replays", ["scenario" => "complete"])
            ->assertOk()
            ->assertJsonPath("data.inserted", 0)
            ->assertJsonPath("data.duplicates", 6);
        $id = $this->getJson($base)
            ->assertOk()
            ->assertJsonPath("data.0.state", "completed")
            ->assertJsonPath("data.0.leg_count", 2)
            ->json("data.0.id");
        $this->getJson("$base/$id")
            ->assertOk()
            ->assertJsonCount(2, "data.legs")
            ->assertJsonCount(5, "data.timeline")
            ->assertJsonPath("data.timeline.0.kind", "started")
            ->assertJsonPath("data.timeline.4.kind", "ended")
            ->assertJsonMissingPath("data.phone");
        $this->postJson("$base/fixture-replays", ["scenario" => "partial"])->assertOk();
        $this->getJson($base . "?per_page=1")
            ->assertJsonPath("data.0.has_gaps", true)
            ->assertJsonPath("data.0.state", "incomplete")
            ->assertJsonPath("meta.total", 2);
        $this->postJson("$base/fixture-replays", ["scenario" => "recovered"])
            ->assertOk()
            ->assertJsonPath("data.inserted", 1);
        $this->getJson($base)
            ->assertJsonPath("data.0.has_gaps", false)
            ->assertJsonPath("data.0.state", "completed");
        $this->getJson($base . "?per_page=1&page=2")->assertJsonPath("data.0.id", $id);
        [$outsider] = $this->member();
        $this->asMember($outsider);
        $this->getJson("$base/$id")->assertNotFound();
        $this->postJson("$base/fixture-replays", ["scenario" => "partial"])->assertNotFound();
    }

    public function test_unexpected_provider_data_never_leaves_the_approved_projection(): void
    {
        [$actor, $org] = $this->member();
        $this->asMember($actor);
        $base = "/api/v1/organizations/{$org->id}/calls";
        $event = [
            "organization_id" => $org->id,
            "event_id" => "same",
            "correlation_id" => "synthetic",
            "leg_ref" => "a",
            "kind" => "started",
            "observed_at" => "2026-12-01T09:00:00Z",
            "contact" => "sensitive-fixture-field",
        ];
        $mock = $this->mock(ProviderRead::class);
        $mock
            ->shouldReceive("callEvents")
            ->twice()
            ->andReturn([$event], [$event, [...$event, "kind" => "ended"]]);
        $this->postJson("$base/fixture-replays", ["scenario" => "complete"])->assertOk();
        $id = $this->getJson($base)->json("data.0.id");
        $this->getJson("$base/$id")
            ->assertOk()
            ->assertDontSee("sensitive-fixture-field")
            ->assertJsonMissingPath("data.timeline.0.contact");
        $this->postJson("$base/fixture-replays", ["scenario" => "complete"])
            ->assertServiceUnavailable()
            ->assertDontSee("sensitive-fixture-field");
        $this->getJson("$base/$id")->assertJsonCount(1, "data.timeline");
    }

    public function test_customer_number_and_hangup_party_are_stored_but_never_exposed_in_call_history(): void
    {
        [$actor, $org] = $this->member();
        $this->asMember($actor);
        $base = "/api/v1/organizations/{$org->id}/calls";
        $this->postJson("$base/fixture-replays", ["scenario" => "complete"])->assertOk();
        $this->assertDatabaseHas("call_records", [
            "organization_id" => $org->id,
            "correlation_id" => "case-01",
            "customer_number" => "+15550100117",
            "hangup_party" => "agent",
        ]);
        $id = $this->getJson($base)->json("data.0.id");
        $this->getJson("$base/$id")->assertOk()->assertDontSee("+15550100117")->assertJsonMissingPath("data.customer_number");
    }

    public function test_malformed_or_contradictory_party_data_is_rejected(): void
    {
        [$actor, $org] = $this->member();
        $this->asMember($actor);
        $base = "/api/v1/organizations/{$org->id}/calls";
        $event = fn (array $extra) => [
            "organization_id" => $org->id, "event_id" => "e-" . md5(json_encode($extra)), "correlation_id" => "party-case",
            "leg_ref" => "a", "kind" => "started", "observed_at" => "2026-12-01T09:00:00Z", ...$extra,
        ];
        $mock = $this->mock(ProviderRead::class);
        $mock->shouldReceive("callEvents")->andReturn(
            [$event(["customer_number" => "0300-1234567"])],
            [$event(["hangup_party" => "agent"])],
            [$event(["kind" => "ended", "hangup_party" => "caller"])],
            [$event(["customer_number" => "+15550100190"]), $event(["kind" => "ended", "customer_number" => "+15550100191", "observed_at" => "2026-12-01T09:01:00Z"])],
        );
        foreach (range(1, 4) as $attempt) {
            $this->postJson("$base/fixture-replays", ["scenario" => "complete"])->assertServiceUnavailable();
        }
        $this->assertDatabaseMissing("call_records", ["organization_id" => $org->id, "customer_number" => "+15550100191"]);
    }
}
