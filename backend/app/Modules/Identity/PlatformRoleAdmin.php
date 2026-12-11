<?php

declare(strict_types=1);

namespace App\Modules\Identity;

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class PlatformRoleAdmin
{
    /** @param list<string>|null $permissions null keeps the current permissions (an empty list for a new role) */
    public function save(Request $request, string $name, ?int $id = null, ?string $expected = null, ?array $permissions = null): PlatformRole
    {
        $name = Str::squish($name);
        $key = Str::lower($name);
        if (in_array(preg_replace('/[ ._-]+/', '', $key), ['admin', 'superadmin', 'agent'], true)) {
            throw ValidationException::withMessages(['name' => ['Choose a name distinct from the built-in roles.']]);
        }

        try {
            return DB::transaction(function () use ($request, $name, $key, $id, $expected, $permissions): PlatformRole {
                $actor = $this->authorizeManager($request);
                $role = $id === null ? new PlatformRole() : $this->lockedRole($id, $expected);
                $role->fill(['name' => $name, 'name_key' => $key]);
                $before = $id === null ? [] : $role->extraPermissions();
                if ($permissions !== null) {
                    // Nobody can hand out a permission they do not hold themselves.
                    $missing = array_diff($permissions, $actor->permissions());
                    if ($missing !== []) {
                        throw ValidationException::withMessages(['permissions' => ['You cannot grant a permission you do not have: '.implode(', ', $missing).'.']]);
                    }
                    $role->permissions = array_values(array_unique($permissions));
                } elseif ($id === null) {
                    $role->permissions = [];
                }
                if ($role->isDirty()) {
                    $role->save();
                    AuditTrail::record($request, $id === null ? 'identity.role.created' : 'identity.role.updated', 'platform', $role->id);
                    $after = $role->extraPermissions();
                    if ($before !== $after) {
                        AuditTrail::record($request, 'identity.role.permissions.changed', 'platform', $role->id,
                            ['from' => implode(',', array_diff($before, $after)) ?: '—', 'to' => implode(',', array_diff($after, $before)) ?: '—']);
                    }
                }

                return $role->loadCount(['accounts as active_users' => fn ($query) => $query->where('active', true)])
                    ->loadExists('accounts');
            }, 3);
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['name' => ['A role with this name already exists.']]);
        }
    }

    public function delete(Request $request, int $id, string $expected): void
    {
        DB::transaction(function () use ($request, $id, $expected): void {
            $this->authorizeManager($request);
            $role = $this->lockedRole($id, $expected);
            abort_if($role->accounts()->exists(), 409);
            $role->delete();
            AuditTrail::record($request, 'identity.role.deleted', 'platform', $id);
        }, 3);
    }

    private function authorizeManager(Request $request): User
    {
        $actor = User::query()->lockForUpdate()->findOrFail($request->user()->id);
        Gate::forUser($actor)->authorize('manageRoles', User::class);

        return $actor;
    }

    private function lockedRole(int $id, ?string $expected): PlatformRole
    {
        $role = PlatformRole::query()->lockForUpdate()->findOrFail($id);
        abort_if($role->name !== $expected, 409);

        return $role;
    }
}
