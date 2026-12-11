<?php

declare(strict_types=1);

namespace App\Modules\Organizations;

use App\Modules\Foundation\Http\ApiResponse;
use App\Modules\Identity\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class MembershipController
{
    public function __construct(private readonly DirectoryAccess $access) {}

    public function index(DirectoryRequest $request, int $organization): JsonResponse
    {
        DirectoryAccess::scope($request->user(), $organization);
        return ApiResponse::page(
            $request,
            $this->rows($organization)
                ->orderBy("u.name")
                ->orderBy("u.id")
                ->paginate($request->integer("per_page", 25)),
        );
    }

    public function show(DirectoryRequest $request, int $organization, int $member): JsonResponse
    {
        DirectoryAccess::scope($request->user(), $organization);
        return ApiResponse::success(
            $request,
            (array) $this->rows($organization)->where("m.user_id", $member)->firstOrFail(),
        );
    }

    public function store(DirectoryRequest $request, int $organization): JsonResponse
    {
        $result = $this->access->change($request, $organization, "own", "membership.created", function (
            Organization $scope,
        ) use ($request): array {
            $data = $request->validated();
            $id = $data["user_id"];
            $target = User::query()->whereKey($id)->where("active", true)->first();
            if (! $target) {
                throw ValidationException::withMessages(["user_id" => ["Select an active user."]]);
            }
            $this->authorizeTarget($request->user(), $target);
            unset($data["user_id"]);
            $this->checkTeam($scope, $data);
            $scope->members()->attach($id, $data);
            return (array) $this->rows($scope->id)->where("m.user_id", $id)->firstOrFail();
        });
        return ApiResponse::success($request, $result, 201);
    }

    public function update(DirectoryRequest $request, int $organization, int $member): JsonResponse
    {
        $result = $this->access->change($request, $organization, "own", "membership.updated", function (
            Organization $scope,
        ) use ($request, $member): array {
            $record = $this->rows($scope->id)->where("m.user_id", $member)->firstOrFail();
            $this->authorizeTarget($request->user(), User::query()->findOrFail($member));
            $data = $request->validated();
            if ($data === []) {
                throw ValidationException::withMessages(["role" => ["Supply a role or team assignment."]]);
            }
            $this->checkTeam($scope, $data);
            if (isset($data["role"]) && $data["role"] !== "owner") {
                $this->keepOwner($scope, $record);
            }
            $scope->members()->updateExistingPivot($member, $data);
            return (array) $this->rows($scope->id)->where("m.user_id", $member)->firstOrFail();
        });
        return ApiResponse::success($request, $result);
    }

    public function destroy(DirectoryRequest $request, int $organization, int $member): JsonResponse
    {
        $result = $this->access->change($request, $organization, "own", "membership.removed", function (
            Organization $scope,
        ) use ($request, $member): array {
            $record = $this->rows($scope->id)->where("m.user_id", $member)->firstOrFail();
            $this->authorizeTarget($request->user(), User::query()->findOrFail($member));
            $this->keepOwner($scope, $record);
            $scope->members()->detach($member);
            return ["id" => $member];
        });
        return ApiResponse::success($request, $result);
    }

    public function agentGroup(DirectoryRequest $request, int $organization, int $member): JsonResponse
    {
        $result = $this->access->change($request, $organization, 'manage', 'membership.agent_group.updated',
            function (Organization $scope) use ($request, $member): array {
                $record = $this->rows($scope->id)->where('m.user_id', $member)->firstOrFail();
                abort_unless($record->is_agent && $record->active, 403);
                $data = $request->validated();
                $this->checkTeam($scope, $data);
                $scope->members()->updateExistingPivot($member, $data);

                return (array) $this->rows($scope->id)->where('m.user_id', $member)->firstOrFail();
            });

        return ApiResponse::success($request, $result);
    }

    private function rows(int $organization): Builder
    {
        return DB::table("organization_memberships as m")
            ->join("users as u", "u.id", "=", "m.user_id")
            ->where("m.organization_id", $organization)
            ->select('u.id', 'u.name', 'm.role', 'm.team_id', 'u.active')
            ->selectRaw("u.platform_role = 'agent' AS is_agent")
            ->selectRaw('CASE WHEN u.suspended_at IS NOT NULL THEN 1 ELSE 0 END = 1 AS suspended')
            ->selectRaw("CASE WHEN u.platform_role = 'admin' THEN 9 ELSE COALESCE(u.user_level, ".\App\Modules\Identity\UserLevels::defaultSql('u').') END AS level');
    }

    private function authorizeTarget(User $actor, User $target): void
    {
        abort_if($target->isSuperAdmin() && ! $actor->isSuperAdmin(), 403);
    }

    private function keepOwner(Organization $scope, object $record): void
    {
        abort_if(
            $record->role === "owner" &&
                !$scope
                    ->members()
                    ->wherePivot("role", "owner")
                    ->where("users.active", true)
                    ->where("users.id", "<>", $record->id)
                    ->exists(),
            409,
        );
    }

    private function checkTeam(Organization $scope, array $data): void
    {
        if (isset($data["team_id"])) {
            $scope->teams()->findOrFail($data["team_id"]);
        }
    }
}
