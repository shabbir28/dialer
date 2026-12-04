<?php

declare(strict_types=1);

namespace App\Modules\Organizations;

use App\Modules\Foundation\Http\ApiResponse;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

final class SettingsController
{
    public function __construct(private readonly DirectoryAccess $access) {}

    public function show(DirectoryRequest $request, int $organization): JsonResponse
    {
        DirectoryAccess::scope($request->user(), $organization);
        $latest = $this->versions($organization)->first();
        return ApiResponse::success(
            $request,
            $latest
                ? $this->view($latest)
                : [
                    "version" => 0,
                    "timezone" => "UTC",
                    "week_start" => "monday",
                    "changed_at" => null,
                ],
        );
    }

    public function history(DirectoryRequest $request, int $organization): JsonResponse
    {
        DirectoryAccess::scope($request->user(), $organization);
        return ApiResponse::page(
            $request,
            $this->versions($organization)->paginate($request->integer("per_page", 25)),
            $this->view(...),
        );
    }

    public function store(DirectoryRequest $request, int $organization): JsonResponse
    {
        $result = $this->access->change($request, $organization, "manage", "settings.revised", function (
            Organization $scope,
        ) use ($request): array {
            $latest = (int) ($this->versions($scope->id)->value("version") ?? 0);
            abort_if($request->integer("expected_version") !== $latest, 409);
            DB::table("organization_settings_versions")->insert([
                "organization_id" => $scope->id,
                "version" => $latest + 1,
                "timezone" => $request->validated("timezone"),
                "week_start" => $request->validated("week_start"),
                "changed_at" => now(),
            ]);
            return $this->view($this->versions($scope->id)->first());
        });
        return ApiResponse::success($request, $result, 201);
    }

    private function versions(int $organization): Builder
    {
        return DB::table("organization_settings_versions")
            ->where("organization_id", $organization)
            ->orderByDesc("version")
            ->select("version", "timezone", "week_start", "changed_at");
    }

    private function view(object $row): array
    {
        return [
            "version" => $row->version,
            "timezone" => $row->timezone,
            "week_start" => $row->week_start,
            "changed_at" => Carbon::parse($row->changed_at)->utc()->toIso8601String(),
        ];
    }
}
