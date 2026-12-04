<?php

declare(strict_types=1);

namespace Tests\Integration;

use Illuminate\Support\Facades\DB;

final class RoutingAndDialingTest extends WorkspaceTestCase
{
    public function test_approved_local_destinations_version_conflicts_and_deterministic_routing(): void
    {
        [$owner, $org] = $this->member();
        $this->asMember($owner);
        $queue = fn($code, $status) => DB::table("inbound_destinations")->insertGetId([
            "organization_id" => $org->id,
            "code" => $code,
            "name" => $code,
            "kind" => "queue",
            "status" => $status,
        ]);
        $primary = $queue("primary", "approved");
        $backup = $queue("backup", "approved");
        $draft = $queue("draft", "draft");
        $base = "/api/v1/organizations/{$org->id}/routing-policies";
        $this->postJson($base, [
            "name" => "Local policy",
            "primary_queue_id" => $draft,
        ])->assertUnprocessable();
        $this->postJson($base, [
            "name" => "Local policy",
            "primary_queue_id" => $primary,
            "carrier_asset_id" => 999999,
        ])->assertUnprocessable();
        $id = $this->postJson($base, ["name" => "Local policy", "primary_queue_id" => $primary])
            ->assertCreated()
            ->json("data.id");
        $this->getJson($base)->assertOk()->assertJsonPath("data.0.id", $id)->assertJsonPath("meta.total", 1);
        $this->postJson("$base/$id/versions", [
            "expected_version" => 1,
            "primary_queue_id" => $primary,
            "fallback_queue_id" => $backup,
        ])
            ->assertCreated()
            ->assertJsonPath("data.version", 2);
        $this->getJson("$base/$id/versions")->assertOk()->assertJsonPath("meta.total", 2)
            ->assertJsonPath("data.0.version", 2)->assertJsonPath("data.0.review_state", "draft");
        $this->postJson("$base/$id/versions", [
            "expected_version" => 1,
            "primary_queue_id" => $primary,
        ])->assertConflict();
        $sim = [
            "version" => 2,
            "scenario" => "busy",
            "direction" => "inbound",
            "evaluated_at" => "2026-12-01T09:30:00Z",
        ];
        foreach ([1, 2] as $_) {
            $this->postJson("$base/$id/simulations", $sim)
                ->assertCreated()
                ->assertJsonPath("data.decision", "selected")
                ->assertJsonPath("data.destination_id", $backup);
        }
        $this->getJson("$base/$id/simulations")
            ->assertOk()
            ->assertJsonPath("meta.total", 2);
        $out = [...$sim, "direction" => "outbound", "subject_ref" => "fixture:review"];
        $this->postJson("$base/$id/simulations", $out)
            ->assertCreated()
            ->assertJsonPath("data.decision", "denied")
            ->assertJsonPath("data.destination_id", null);
        DB::table("inbound_destinations")
            ->where("id", $backup)
            ->update(["status" => "draft"]);
        $this->postJson("$base/$id/simulations", $sim)
            ->assertCreated()
            ->assertJsonPath("data.reason", "destination_approval_unavailable");
        [$other, $foreign] = $this->member("owner", "auditor");
        $this->asMember($other);
        $this->getJson($base)->assertNotFound();
        $this->getJson("$base/$id/versions")->assertNotFound();
        $this->postJson("/api/v1/organizations/{$foreign->id}/routing-policies", [
            "name" => "Denied",
            "primary_queue_id" => $primary,
        ])->assertForbidden();
    }

    public function test_dialing_dry_run_honors_consent_and_replay_has_no_external_effects(): void
    {
        [$owner, $org] = $this->member();
        $this->asMember($owner);
        $campaign = DB::table("campaigns")->insertGetId([
            "organization_id" => $org->id,
            "code" => "training",
            "name" => "Training",
            "kind" => "service",
            "created_at" => now(),
            "updated_at" => now(),
        ]);
        $prefix = "/api/v1/organizations/{$org->id}";
        $this->getJson("$prefix/dialing/capabilities")
            ->assertOk()
            ->assertJsonPath("data.live_activation", false)
            ->assertJsonPath("data.native_status", "unverified");
        $input = [
            "campaign_id" => $campaign,
            "mode" => "eligibility_dry_run",
            "subject_ref" => "fixture:contact",
            "evaluated_at" => "2026-12-01T09:30:00Z",
        ];
        $this->postJson("$prefix/dialing/simulations", $input)
            ->assertCreated()
            ->assertJsonPath("data.live_activation", false)
            ->assertJsonPath("data.outcome", "blocked");
        $this->postJson("$prefix/dialing/simulations", [
            ...$input,
            "mode" => "originate",
        ])->assertUnprocessable();
        $this->postJson("$prefix/dialing/simulations", [
            ...$input,
            "phone" => "ignored",
        ])->assertUnprocessable();
        $this->postJson("$prefix/calls/fixture-replays", ["scenario" => "complete"])->assertOk();
        $id = $this->getJson("$prefix/calls")->json("data.0.id");
        $history = [
            "campaign_id" => $campaign,
            "call_id" => $id,
            "mode" => "history_replay",
            "evaluated_at" => $input["evaluated_at"],
        ];
        $this->postJson("$prefix/dialing/simulations", $history)
            ->assertCreated()
            ->assertJsonPath("data.outcome", "replayed")
            ->assertJsonPath("data.source", "synthetic");
        $this->getJson("$prefix/dialing/simulations")
            ->assertOk()
            ->assertJsonPath("meta.total", 2);
        [$other, $foreign] = $this->member();
        $this->asMember($other);
        $this->postJson("/api/v1/organizations/{$foreign->id}/dialing/simulations", $input)->assertNotFound();
    }
}
