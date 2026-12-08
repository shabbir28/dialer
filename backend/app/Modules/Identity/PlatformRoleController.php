<?php

declare(strict_types=1);

namespace App\Modules\Identity;

use App\Modules\Foundation\Http\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

final class PlatformRoleController
{
    private const NAME = ['required', 'string', 'max:80', 'regex:/\A[\pL\pN][\pL\pN ._-]*\z/uD'];
    private const ORIGINAL = ['required', 'string', 'max:80'];

    public function __construct(private readonly PlatformRoleAdmin $admin) {}

    public function index(Request $request): JsonResponse
    {
        Gate::authorize('viewRoles', User::class);
        [$page, $limit] = IdentityInput::pagination($request);
        $canManage = Gate::allows('manageRoles', User::class);
        $roles = PlatformRole::query()
            ->orderBy('name_key')->orderBy('id')
            ->when($canManage, fn ($query) => $query->withExists('accounts'))
            ->withCount(['accounts as active_users' => fn ($query) => $query
                ->where('active', true)->visibleInIdentityDirectory($request->user())])
            ->paginate($limit, ['*'], 'page', $page);

        return ApiResponse::page($request, $roles, fn (PlatformRole $role) => $this->summary($role, $canManage));
    }

    public function store(Request $request): JsonResponse
    {
        Gate::authorize('manageRoles', User::class);
        $values = IdentityInput::read($request, ['name' => self::NAME]);
        $role = $this->admin->save($request, $values['name']);

        return ApiResponse::success($request, $this->summary($role, true), 201);
    }

    public function update(Request $request, int $role): JsonResponse
    {
        Gate::authorize('manageRoles', User::class);
        $values = IdentityInput::read($request, ['name' => self::NAME, 'expected_name' => self::ORIGINAL]);
        $updated = $this->admin->save($request, $values['name'], $role, $values['expected_name']);

        return ApiResponse::success($request, $this->summary($updated, true));
    }

    public function destroy(Request $request, int $role): JsonResponse
    {
        Gate::authorize('manageRoles', User::class);
        $values = IdentityInput::read($request, ['expected_name' => self::ORIGINAL]);
        $this->admin->delete($request, $role, $values['expected_name']);

        return ApiResponse::success($request, ['deleted' => true]);
    }

    private function summary(PlatformRole $role, bool $canManage): array
    {
        return [
            'role' => $role->code(), 'name' => $role->name, 'active_users' => (int) $role->active_users,
            'can_delete' => $canManage && $role->accounts_exists === false,
        ];
    }
}
