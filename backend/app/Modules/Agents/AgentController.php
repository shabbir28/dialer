<?php

declare(strict_types=1);

namespace App\Modules\Agents;

use App\Modules\Foundation\Http\ApiResponse;
use App\Modules\Organizations\DirectoryAccess;
use App\Modules\Organizations\Organization;
use App\Modules\Provider\ProviderRead;
use Illuminate\Http\JsonResponse;

final class AgentController
{
    public function __construct(
        private readonly DirectoryAccess $access,
        private readonly AgentObservation $projector,
        private readonly ProviderRead $source,
    ) {}

    public function index(AgentRequest $request, int $organization): JsonResponse
    {
        DirectoryAccess::scope($request->user(), $organization);
        $rows = RegisteredAgent::where("organization_id", $organization)
            ->orderBy("name")
            ->orderBy("id")
            ->paginate($request->integer("per_page", 25));
        $leads = \Illuminate\Support\Facades\DB::table("users")
            ->whereIn("id", collect($rows->items())->pluck("team_lead_id")->filter()->all())
            ->pluck("name", "id")
            ->all();
        $place = $this->placement($organization, collect($rows->items())->pluck("user_id")->filter()->all());
        return ApiResponse::page(
            $request,
            $rows,
            fn(RegisteredAgent $row) => $row->summary() + [
                "campaign" => $place[$row->user_id]["campaign"] ?? null,
                "user_group" => $place[$row->user_id]["user_group"] ?? null,
                "extension" => $place[$row->user_id]["extension"] ?? null,
                "team_lead" => $leads[$row->team_lead_id] ?? null,
            ],
        );
    }

    /** @return array<int, array{campaign: ?string, user_group: ?string, extension: ?string}> by account id */
    private function placement(int $organization, array $users): array
    {
        if ($users === []) {
            return [];
        }
        $out = [];
        $campaigns = \Illuminate\Support\Facades\DB::table("campaign_assignments as a")
            ->join("campaigns as c", "c.id", "=", "a.campaign_id")
            ->leftJoin("campaigns as p", "p.id", "=", "c.parent_id")
            ->where("a.organization_id", $organization)
            ->whereIn("a.user_id", $users)
            ->orderBy("c.name")
            ->get(["a.user_id", "c.name", "p.name as parent"]);
        foreach ($campaigns as $row) {
            $slot = &$out[(int) $row->user_id];
            $slot ??= ["campaign" => null, "user_group" => null, "extension" => null];
            if ($row->parent !== null) {
                $slot["campaign"] = $row->parent;
                $slot["user_group"] = $slot["user_group"] === null ? $row->name : $slot["user_group"] . ", " . $row->name;
            } else {
                $slot["campaign"] ??= $row->name;
            }
            unset($slot);
        }
        $profiles = \App\Modules\Workspace\ConfigurationRecord::where("organization_id", $organization)
            ->where("kind", "extension-profiles")
            ->get();
        foreach ($profiles as $profile) {
            $id = (int) ($profile->fields["assigned_user_id"] ?? 0);
            if (!in_array($id, $users, true)) {
                continue;
            }
            $out[$id] ??= ["campaign" => null, "user_group" => null, "extension" => null];
            $out[$id]["extension"] = (string) ($profile->fields["number"] ?? "");
        }
        return $out;
    }

    public function show(AgentRequest $request, int $organization, int $agent): JsonResponse
    {
        DirectoryAccess::scope($request->user(), $organization);
        return ApiResponse::success($request, $this->row($organization, $agent)->summary());
    }

    public function store(AgentRequest $request, int $organization): JsonResponse
    {
        $data = $this->access->change($request, $organization, "manage", "agent.registered", function (
            Organization $scope,
        ) use ($request): array {
            $record = RegisteredAgent::create([
                "organization_id" => $scope->id,
                ...$request->validated(),
            ])->refresh();
            $this->replayEvents($record);
            \Illuminate\Support\Facades\DB::afterCommit(
                fn() => event("agents.observations.changed", [$scope->id]),
            );
            return $record->summary();
        });
        return ApiResponse::success($request, $data, 201);
    }

    public function update(AgentRequest $request, int $organization, int $agent): JsonResponse
    {
        $data = $this->access->change($request, $organization, "manage", "agent.renamed", function () use (
            $request,
            $organization,
            $agent,
        ): array {
            $record = $this->row($organization, $agent);
            $values = $request->validated();
            if (($values["team_lead_id"] ?? null) !== null) {
                // Only an active Team Lead of this organization can be chosen.
                $isLead = \Illuminate\Support\Facades\DB::table("users")
                    ->join("organization_memberships as m", "m.user_id", "=", "users.id")
                    ->where("m.organization_id", $organization)
                    ->where("users.id", $values["team_lead_id"])
                    ->where("users.platform_role", "team_lead")
                    ->where("users.active", true)
                    ->whereNull("users.deleted_at")
                    ->exists();
                if (!$isLead) {
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        "team_lead_id" => ["Choose a Team Lead of this organization."],
                    ]);
                }
            }
            $record->update($values);
            \Illuminate\Support\Facades\DB::afterCommit(
                fn() => event("agents.observations.changed", [$organization]),
            );
            return $record->summary();
        });
        return ApiResponse::success($request, $data);
    }

    public function destroy(AgentRequest $request, int $organization, int $agent): JsonResponse
    {
        $data = $this->access->change($request, $organization, "manage", "agent.archived", function () use (
            $organization,
            $agent,
        ): array {
            $this->row($organization, $agent)->delete();
            \Illuminate\Support\Facades\DB::afterCommit(
                fn() => event("agents.observations.changed", [$organization]),
            );
            return ["id" => $agent];
        });
        return ApiResponse::success($request, $data);
    }

    public function observe(AgentRequest $request, int $organization, int $agent): JsonResponse
    {
        $data = $this->access->change(
            $request,
            $organization,
            "manage",
            $request->route()->getName(),
            function () use ($request, $organization, $agent): array {
                $record = $this->row($organization, $agent);
                $outcome = $request->routeIs("agents.replay")
                    ? $this->replayEvents($record)
                    : $this->projector->apply(
                        $record,
                        $request->validated("event_id"),
                        $request->validated("state"),
                        $request->validated("observed_at"),
                    );
                if (in_array($outcome, ["applied", "stale"], true)) {
                    \Illuminate\Support\Facades\DB::afterCommit(
                        fn() => event("agents.observations.changed", [$organization]),
                    );
                }
                return ["id" => $agent, "outcome" => $outcome, "agent" => $record->summary()];
            },
        );
        unset($data["id"]);
        return ApiResponse::success($request, $data);
    }

    private function row(int $organization, int $agent): RegisteredAgent
    {
        return RegisteredAgent::where("organization_id", $organization)->findOrFail($agent);
    }

    private function replayEvents(RegisteredAgent $record): string
    {
        $result = "unmapped";
        foreach ($this->source->events($record->organization_id) as $event) {
            if ($event["kind"] !== "agent" || $event["provider_id"] !== $record->provider_id) {
                continue;
            }
            $state = in_array($event["state"], AgentObservation::states(), true)
                ? $event["state"]
                : "unknown";
            $outcome = $this->projector->apply($record, $event["event_id"], $state, $event["observed_at"]);
            if ($result !== "applied") {
                $result = $outcome;
            }
        }
        return $result;
    }
}
