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
    public function save(Request $request, string $name, ?int $id = null, ?string $expected = null): PlatformRole
    {
        $name = Str::squish($name);
        $key = Str::lower($name);
        if (in_array(preg_replace('/[ ._-]+/', '', $key), ['admin', 'superadmin', 'agent'], true)) {
            throw ValidationException::withMessages(['name' => ['Choose a name distinct from the built-in roles.']]);
        }

        try {
            return DB::transaction(function () use ($request, $name, $key, $id, $expected): PlatformRole {
                $this->authorizeManager($request);
                $role = $id === null ? new PlatformRole() : $this->lockedRole($id, $expected);
                $role->fill(['name' => $name, 'name_key' => $key]);
                if ($role->isDirty()) {
                    $role->save();
                    AuditTrail::record($request, $id === null ? 'identity.role.created' : 'identity.role.updated', 'platform', $role->id);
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

    private function authorizeManager(Request $request): void
    {
        $actor = User::query()->lockForUpdate()->findOrFail($request->user()->id);
        Gate::forUser($actor)->authorize('manageRoles', User::class);
    }

    private function lockedRole(int $id, ?string $expected): PlatformRole
    {
        $role = PlatformRole::query()->lockForUpdate()->findOrFail($id);
        abort_if($role->name !== $expected, 409);

        return $role;
    }
}
