<?php

declare(strict_types=1);

namespace App\Modules\Organizations;

use App\Modules\Foundation\Http\ApiResponse;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Http\JsonResponse;
use Illuminate\Validation\ValidationException;

final class StructureController
{
    public function __construct(private readonly DirectoryAccess $access) {}

    public function index(DirectoryRequest $request, int $organization): JsonResponse
    {
        $scope = DirectoryAccess::scope($request->user(), $organization);
        $rows = $this->records($scope, $request)
            ->orderBy("name")
            ->orderBy("id")
            ->paginate($request->integer("per_page", 25));
        return ApiResponse::page($request, $rows);
    }

    public function show(DirectoryRequest $request, int $organization, int $id): JsonResponse
    {
        $scope = DirectoryAccess::scope($request->user(), $organization);
        return ApiResponse::success($request, $this->records($scope, $request)->findOrFail($id)->toArray());
    }

    public function store(DirectoryRequest $request, int $organization): JsonResponse
    {
        $result = $this->access->change(
            $request,
            $organization,
            "manage",
            $request->route()->getName(),
            function (Organization $scope) use ($request): array {
                $data = $request->validated();
                if (isset($data["branch_id"])) {
                    $scope->branches()->findOrFail($data["branch_id"]);
                }
                return $this->records($scope, $request)->create($data)->refresh()->toArray();
            },
        );
        return ApiResponse::success($request, $result, 201);
    }

    public function update(DirectoryRequest $request, int $organization, int $id): JsonResponse
    {
        $result = $this->access->change(
            $request,
            $organization,
            "manage",
            $request->route()->getName(),
            function (Organization $scope) use ($request, $id): array {
                $row = $this->records($scope, $request)->findOrFail($id);
                $data = $request->validated();
                if ($data === []) {
                    throw ValidationException::withMessages(['input' => ['Include at least one change.']]);
                }
                if (isset($data["branch_id"])) {
                    $scope->branches()->findOrFail($data["branch_id"]);
                }
                $row->update($data);
                return $row->refresh()->toArray();
            },
        );
        return ApiResponse::success($request, $result);
    }

    public function destroy(DirectoryRequest $request, int $organization, int $id): JsonResponse
    {
        $result = $this->access->change(
            $request,
            $organization,
            "manage",
            $request->route()->getName(),
            function (Organization $scope) use ($request, $id): array {
                $this->records($scope, $request)->findOrFail($id)->delete();
                return ["id" => $id];
            },
        );
        return ApiResponse::success($request, $result);
    }

    private function records(Organization $scope, DirectoryRequest $request): HasMany
    {
        return $request->routeIs("branches.*") ? $scope->branches() : $scope->teams();
    }
}
