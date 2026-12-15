<?php

declare(strict_types=1);

namespace App\Modules\Dialing;

use App\Modules\Calls\CallRecord;
use App\Modules\Compliance\ContactEligibility;
use App\Modules\Foundation\Http\ApiResponse;
use App\Modules\Organizations\DirectoryAccess;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

final class DialingController
{
    public function __construct(
        private readonly DirectoryAccess $access,
        private readonly ContactEligibility $eligibility,
    ) {}

    public function capabilities(DialingRequest $r, int $organization): JsonResponse
    {
        DirectoryAccess::scope($r->user(), $organization);
        return ApiResponse::success($r, [
            "provider_owner" => "VICIdial",
            "call_control_owner" => "Asterisk",
            "native_status" => "unverified",
            "live_activation" => false,
            "simulation_modes" => ["eligibility_dry_run", "history_replay"],
            "required_reviews" => [
                "installed_capabilities",
                "compliance",
                "telephony_specialist",
                "isolated_lab",
            ],
        ]);
    }

    public function history(DialingRequest $r, int $organization): JsonResponse
    {
        DirectoryAccess::scope($r->user(), $organization);
        $rows = DB::table("dialing_simulations")
            ->where("organization_id", $organization)
            ->orderByDesc("id")
            ->paginate($r->integer("per_page", 25));
        return ApiResponse::page($r, $rows, $this->view(...));
    }

    /** What the server auto-dialer really did: each number it placed or refused, newest first. Numbers are masked. */
    public function attempts(DialingRequest $r, int $organization): JsonResponse
    {
        DirectoryAccess::scope($r->user(), $organization);
        $rows = DB::table("auto_dial_attempts as a")
            ->leftJoin("campaigns as c", "c.id", "=", "a.campaign_id")
            ->where("a.organization_id", $organization)
            ->orderByDesc("a.id")
            ->select("a.id", "a.number", "a.outcome", "a.created_at", "c.name as campaign")
            ->paginate($r->integer("per_page", 25));
        return ApiResponse::page($r, $rows, fn(object $row): array => [
            "id" => (int) $row->id,
            "campaign" => $row->campaign ?? "Unknown campaign",
            "number" => "••••" . substr((string) $row->number, -4),
            "outcome" => $row->outcome,
            "placed_at" => CarbonImmutable::parse($row->created_at)->utc()->toISOString(),
        ]);
    }

    public function simulate(DialingRequest $r, int $organization): JsonResponse
    {
        $data = $this->access->change($r, $organization, "manage", "dialing.simulated", function () use (
            $r,
            $organization,
        ): array {
            $input = $r->validated();
            $campaign = DB::table("campaigns")
                ->where(["id" => $input["campaign_id"], "organization_id" => $organization])
                ->whereNull("archived_at")
                ->firstOrFail();
            abort_unless(app(\App\Modules\Campaigns\CampaignAccess::class)->allows($r->user(), $organization, $campaign->id), 404);
            $steps = ["fixture_selected", "campaign_scope_verified"];
            if ($input["mode"] === "history_replay") {
                $call = CallRecord::where("organization_id", $organization)->findOrFail($input["call_id"]);
                $events = DB::table("call_events")
                    ->where("call_id", $call->id)
                    ->orderBy("observed_at")
                    ->orderBy("event_id")
                    ->pluck("kind")
                    ->all();
                $steps = [
                    ...$steps,
                    "history_selected",
                    ...$events,
                    $call->has_gaps ? "incomplete_history" : "history_replayed",
                ];
                $outcome = "replayed";
            } else {
                $decision = $this->eligibility->evaluate(
                    $organization,
                    $input["subject_ref"],
                    "voice",
                    CarbonImmutable::parse($input["evaluated_at"]),
                );
                $steps = [...$steps, "eligibility_checked", $decision["reason"]];
                $outcome = $decision["eligible"] ? "eligible_for_review" : "blocked";
            }
            $id = DB::table("dialing_simulations")->insertGetId([
                "organization_id" => $organization,
                "campaign_id" => $campaign->id,
                "mode" => $input["mode"],
                "call_id" => $input["call_id"] ?? null,
                "outcome" => $outcome,
                "steps" => json_encode($steps, JSON_THROW_ON_ERROR),
                "evaluated_at" => $input["evaluated_at"],
            ]);
            return $this->view(DB::table("dialing_simulations")->where("id", $id)->first());
        });
        return ApiResponse::success($r, $data, 201);
    }

    private function view(object $row): array
    {
        return [
            ...(array) $row,
            "steps" => json_decode($row->steps, true, flags: JSON_THROW_ON_ERROR),
            "evaluated_at" => CarbonImmutable::parse($row->evaluated_at)->utc()->toISOString(),
            "source" => "synthetic",
            "live_activation" => false,
        ];
    }
}
