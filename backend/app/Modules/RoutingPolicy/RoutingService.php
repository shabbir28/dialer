<?php

declare(strict_types=1);

namespace App\Modules\RoutingPolicy;

use App\Modules\Compliance\ContactEligibility;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class RoutingService
{
    public function __construct(private readonly ContactEligibility $eligibility) {}

    private function allowedQueue(int $org, int $queue): bool
    {
        return DB::table("inbound_destinations")
            ->where(["id" => $queue, "organization_id" => $org, "kind" => "queue", "status" => "approved"])
            ->exists();
    }

    private function allowedCarrier(int $org, int $asset): bool
    {
        return DB::table("carrier_assets as a")
            ->join("carrier_configuration_versions as v", function ($join) {
                $join->on("a.id", "=", "v.registry_id")->on("a.current_version", "=", "v.version");
            })
            ->where([
                "a.organization_id" => $org,
                "a.id" => $asset,
                "v.desired_state" => "online",
                "v.review_state" => "published",
            ])
            ->whereNull("a.archived_at")
            ->whereIn("a.kind", ["endpoint", "carrier"])
            ->exists();
    }

    public function revision(int $org, int $policy, int $version, array $data): array
    {
        $primary = (int) $data["primary_queue_id"];
        $fallback = $data["fallback_queue_id"] ?? null;
        $carrier = $data["carrier_asset_id"] ?? null;
        if (
            !$this->allowedQueue($org, $primary) ||
            ($fallback !== null && !$this->allowedQueue($org, (int) $fallback))
        ) {
            throw ValidationException::withMessages([
                "primary_queue_id" => ["Only approved queues belonging to this organization can be used."],
            ]);
        }
        if ($carrier !== null && !$this->allowedCarrier($org, (int) $carrier)) {
            throw ValidationException::withMessages([
                "carrier_asset_id" => [
                    "Select a locally published online endpoint or carrier in this organization.",
                ],
            ]);
        }
        $row = [
            "organization_id" => $org,
            "policy_id" => $policy,
            "version" => $version,
            "primary_queue_id" => $primary,
            "fallback_queue_id" => $fallback === null ? null : (int) $fallback,
            "carrier_asset_id" => $carrier === null ? null : (int) $carrier,
        ];
        $id = DB::table("routing_policy_versions")->insertGetId($row);
        unset($row["organization_id"]);
        return ["id" => $id, ...$row, "review_state" => "draft"];
    }

    public function simulate(int $org, object $revision, array $input): array
    {
        $queue = $input["scenario"] === "busy" ? $revision->fallback_queue_id : $revision->primary_queue_id;
        $reason = "approved_destination";
        $eligible = true;
        if ($input["direction"] === "outbound") {
            $decision = $this->eligibility->evaluate(
                $org,
                $input["subject_ref"],
                "voice",
                CarbonImmutable::parse($input["evaluated_at"]),
            );
            $eligible = $decision["eligible"];
            if (!$eligible) {
                $reason = $decision["reason"];
            }
        }
        if ($eligible) {
            if ($input["scenario"] === "unavailable" || !$queue) {
                $eligible = false;
                $reason = "destination_unavailable";
            } elseif (
                !$this->allowedQueue($org, $queue) ||
                ($revision->carrier_asset_id && !$this->allowedCarrier($org, $revision->carrier_asset_id))
            ) {
                $eligible = false;
                $reason = "destination_approval_unavailable";
            }
        }
        $trace = [
            "policy_id" => $revision->policy_id,
            "version" => $revision->version,
            "scenario" => $input["scenario"],
            "direction" => $input["direction"],
            "decision" => $eligible ? "selected" : "denied",
            "destination_id" => $eligible ? $queue : null,
            "reason" => $reason,
            "evaluated_at" => $input["evaluated_at"],
        ];
        $id = DB::table("routing_simulations")->insertGetId($trace);
        return ["id" => $id, ...$trace, "source" => "synthetic"];
    }
}
