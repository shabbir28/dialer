<?php

declare(strict_types=1);

namespace App\Modules\Identity;

use App\Modules\Foundation\Http\ApiResponse;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class PlatformRoleController
{
    public function index(Request $request): JsonResponse
    {
        Gate::authorize('viewRoles', User::class);
        [$page, $limit] = IdentityInput::pagination($request);
        $roles = PlatformRole::query()
            ->orderBy('name_key')->orderBy('id')
            ->withCount(['accounts as active_users' => fn ($query) => $query
                ->where('active', true)->visibleInIdentityDirectory($request->user())])
            ->paginate($limit, ['*'], 'page', $page);

        return ApiResponse::page($request, $roles, $this->summary(...));
    }

    public function store(Request $request): JsonResponse
    {
        Gate::authorize('manageRoles', User::class);
        $values = IdentityInput::read($request, ['name' => ['required', 'string', 'max:80', 'regex:/\A[\pL\pN][\pL\pN ._-]*\z/uD']]);
        $name = Str::squish($values['name']);
        $key = Str::lower($name);
        if (in_array(preg_replace('/[ ._-]+/', '', $key), ['admin', 'superadmin', 'agent'], true)) {
            throw ValidationException::withMessages(['name' => ['Choose a name distinct from the built-in roles.']]);
        }

        try {
            $role = DB::transaction(function () use ($request, $name, $key): PlatformRole {
                $actor = User::query()->lockForUpdate()->findOrFail($request->user()->id);
                Gate::forUser($actor)->authorize('manageRoles', User::class);
                $role = PlatformRole::query()->create(['name' => $name, 'name_key' => $key]);
                AuditTrail::record($request, 'identity.role.created', 'platform', $role->id);

                return $role;
            }, 3);
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['name' => ['A role with this name already exists.']]);
        }

        return ApiResponse::success($request, $this->summary($role), 201);
    }

    private function summary(PlatformRole $role): array
    {
        return ['role' => $role->code(), 'name' => $role->name, 'active_users' => (int) ($role->active_users ?? 0)];
    }
}
