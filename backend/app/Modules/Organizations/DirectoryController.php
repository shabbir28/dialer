<?php

declare(strict_types=1);

namespace App\Modules\Organizations;

use App\Modules\Foundation\Http\ApiResponse;
use App\Modules\Identity\AuditTrail;
use App\Modules\Identity\OrganizationRole;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

final class DirectoryController
{
    public function __construct(private readonly DirectoryAccess $access) {}

    public function index(DirectoryRequest $request): JsonResponse
    {
        $actor = $request->user();
        abort_if($actor->currentAccessToken() && !$actor->tokenCan("organizations.read"), 403);
        $paginator = Organization::visibleTo($actor)
            ->orderBy("o.name")
            ->orderBy("o.id")
            ->paginate($request->integer("per_page", 25));
        return ApiResponse::page($request, $paginator, function ($row) use ($actor) {
            $limit = $row->role === 'owner' ? null : OrganizationRole::limit($actor,$row->id);
            return $limit === null ? (array) $row : [...(array)$row,'permissions'=>array_values(array_filter(
                $actor->permissions(), fn ($grant)=>!in_array(explode('.',$grant,2)[0],OrganizationRole::DOMAINS,true)||in_array($grant,$limit,true)))];
        });
    }

    public function store(DirectoryRequest $request): JsonResponse
    {
        Gate::authorize("create", Organization::class);
        $organization = DB::transaction(function () use ($request): Organization {
            $org = Organization::create(["name" => $request->validated("name")]);
            $org->members()->attach($request->user()->getKey(), ["role" => "owner"]);
            AuditTrail::record($request, "organization.created", "organization:" . $org->id, $org->id);
            return $org;
        });
        return ApiResponse::success(
            $request,
            ["id" => $organization->id, "name" => $organization->name, "role" => "owner"],
            201,
        );
    }

    public function show(DirectoryRequest $request, int $organization): JsonResponse
    {
        DirectoryAccess::scope($request->user(), $organization);
        $view = Organization::visibleTo($request->user())->where("o.id", $organization)->firstOrFail();
        return ApiResponse::success($request, (array) $view);
    }

    public function update(DirectoryRequest $request, int $organization): JsonResponse
    {
        $result = $this->access->change($request, $organization, "own", "organization.renamed", function (
            Organization $scope,
        ) use ($request): array {
            $scope->update(["name" => $request->validated("name")]);
            return ["id" => $scope->id, "name" => $scope->name, "role" => "owner"];
        });
        return ApiResponse::success($request, $result);
    }

    public function destroy(DirectoryRequest $request, int $organization): JsonResponse
    {
        $result = $this->access->change($request, $organization, "own", "organization.deleted", function (
            Organization $scope,
        ): array {
            $scope->delete();
            return ["id" => $scope->id];
        });
        return ApiResponse::success($request, $result);
    }
}
