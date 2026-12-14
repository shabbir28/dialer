<?php

declare(strict_types=1);

namespace App\Modules\Organizations;

use App\Modules\Foundation\Http\ApiResponse;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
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
        if ($request->routeIs('teams.*')) {
            $numbers = TeamAssignments::numbers($organization);
            return ApiResponse::page($request, $rows, static fn ($team): array => TeamAssignments::present($team->toArray(), $numbers));
        }
        return ApiResponse::page($request, $rows);
    }

    public function show(DirectoryRequest $request, int $organization, int $id): JsonResponse
    {
        $scope = DirectoryAccess::scope($request->user(), $organization);
        return ApiResponse::success($request, $this->shown($request, $organization, $this->records($scope, $request)->findOrFail($id)->toArray()));
    }

    public function store(DirectoryRequest $request, int $organization): JsonResponse
    {
        $result = $this->access->change(
            $request,
            $organization,
            "manage",
            $request->route()->getName(),
            function (Organization $scope) use ($request, $organization): array {
                $data = $request->validated();
                if (isset($data["branch_id"])) {
                    $scope->branches()->findOrFail($data["branch_id"]);
                }
                if ($request->routeIs('teams.*')) {
                    TeamAssignments::check($organization, $data, null);
                }
                return $this->shown($request, $organization, $this->records($scope, $request)->create($data)->refresh()->toArray());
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
            function (Organization $scope) use ($request, $id, $organization): array {
                $row = $this->records($scope, $request)->findOrFail($id);
                $data = $request->validated();
                if ($data === []) {
                    throw ValidationException::withMessages(['input' => ['Include at least one change.']]);
                }
                if (isset($data["branch_id"])) {
                    $scope->branches()->findOrFail($data["branch_id"]);
                }
                if ($request->routeIs('teams.*')) {
                    TeamAssignments::check($organization, $data, $id);
                }
                $row->update($data);
                return $this->shown($request, $organization, $row->refresh()->toArray());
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

    /** Approved numbers of the organization and the group each one belongs to, for the group editor. */
    public function numbers(DirectoryRequest $request, int $organization): JsonResponse
    {
        DirectoryAccess::scope($request->user(), $organization);
        $holders = [];
        foreach (DB::table('organization_teams')->where('organization_id', $organization)->get(['id', 'name', 'did_ids']) as $team) {
            foreach (json_decode((string) $team->did_ids, true) ?: [] as $id) {
                $holders[(int) $id] = ['id' => (int) $team->id, 'name' => $team->name];
            }
        }
        return ApiResponse::success($request, array_map(
            static fn (array $number): array => $number + ['group' => $holders[$number['id']] ?? null],
            array_values(TeamAssignments::numbers($organization)),
        ));
    }

    private function shown(DirectoryRequest $request, int $organization, array $row): array
    {
        return $request->routeIs('teams.*') ? TeamAssignments::present($row, TeamAssignments::numbers($organization)) : $row;
    }

    private function records(Organization $scope, DirectoryRequest $request): HasMany
    {
        return $request->routeIs("branches.*") ? $scope->branches() : $scope->teams();
    }
}
