<?php

declare(strict_types=1);

namespace App\Modules\RoutingPolicy;

use App\Modules\Foundation\Http\ApiResponse;
use App\Modules\Organizations\DirectoryAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

final class RoutingController
{
    public function __construct(
        private readonly DirectoryAccess $access,
        private readonly RoutingService $routing,
    ) {}

    public function index(RoutingRequest $r, int $organization): JsonResponse
    {
        DirectoryAccess::scope($r->user(), $organization);
        return ApiResponse::page(
            $r,
            DB::table("routing_policies")
                ->where("organization_id", $organization)
                ->orderBy("name")
                ->orderBy("id")
                ->paginate($r->integer("per_page", 25)),
        );
    }

    public function save(RoutingRequest $r, int $organization, ?int $policy = null): JsonResponse
    {
        $data = $this->access->change($r, $organization, "manage", "routing.draft_saved", function () use (
            $r,
            $organization,
            $policy,
        ): array {
            if ($policy === null) {
                $row = [
                    "organization_id" => $organization,
                    "name" => $r->validated("name"),
                    "current_version" => 1,
                ];
                $id = DB::table("routing_policies")->insertGetId($row);
                $this->routing->revision($organization, $id, 1, $r->validated());
                return ["id" => $id, ...$row];
            }
            $record = $this->policy($organization, $policy);
            abort_unless($record->current_version === $r->integer("expected_version"), 409);
            $version = $record->current_version + 1;
            $revision = $this->routing->revision($organization, $policy, $version, $r->validated());
            DB::table("routing_policies")
                ->where("id", $policy)
                ->update(["current_version" => $version]);
            return $revision;
        });
        return ApiResponse::success($r, $data, 201);
    }

    public function versions(RoutingRequest $r, int $organization, int $policy): JsonResponse
    {
        DirectoryAccess::scope($r->user(), $organization);
        $this->policy($organization, $policy);
        $rows = DB::table("routing_policy_versions")
            ->where("policy_id", $policy)
            ->orderByDesc("version")
            ->paginate($r->integer("per_page", 25));
        return ApiResponse::page($r, $rows, static function ($v) {
            unset($v->organization_id);
            return [...(array) $v, "review_state" => "draft"];
        });
    }

    public function simulations(RoutingRequest $r, int $organization, int $policy): JsonResponse
    {
        DirectoryAccess::scope($r->user(), $organization);
        $this->policy($organization, $policy);
        $rows = DB::table("routing_simulations")
            ->where("policy_id", $policy)
            ->orderByDesc("id")
            ->paginate($r->integer("per_page", 25));
        return ApiResponse::page(
            $r,
            $rows,
            fn($row) => [
                ...(array) $row,
                "evaluated_at" => Carbon::parse($row->evaluated_at)->utc()->toISOString(),
                "source" => "synthetic",
            ],
        );
    }

    public function evaluate(RoutingRequest $r, int $organization, int $policy): JsonResponse
    {
        $data = $this->access->change($r, $organization, "manage", "routing.simulated", function () use (
            $r,
            $organization,
            $policy,
        ): array {
            $this->policy($organization, $policy);
            $revision = DB::table("routing_policy_versions")
                ->where(["policy_id" => $policy, "version" => $r->integer("version")])
                ->firstOrFail();
            return $this->routing->simulate($organization, $revision, $r->validated());
        });
        return ApiResponse::success($r, $data, 201);
    }

    private function policy(int $org, int $id): object
    {
        return DB::table("routing_policies")
            ->where(["id" => $id, "organization_id" => $org])
            ->firstOrFail();
    }
}
