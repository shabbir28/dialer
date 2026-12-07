<?php

declare(strict_types=1);

namespace App\Modules\Identity;

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

final class UserAdmin
{
    public function create(Request $request, array $values): User
    {
        try {
            return DB::transaction(function () use ($request, $values): User {
                $actor = User::query()->lockForUpdate()->findOrFail($request->user()->id);
                Gate::forUser($actor)->authorize('create', User::class);
                $user = User::create(['name' => $values['name'], 'email' => $values['email'],
                    'password' => $values['password'], 'platform_role' => User::ROLES[$values['role']]])->refresh();
                AuditTrail::record($request, 'identity.user.created', 'platform', $user->id);

                return $user;
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['email' => ['Email is already in use.']]);
        }
    }

    public function change(Request $request, int $id, string $ability, array $changes = []): User
    {
        return DB::transaction(function () use ($request, $id, $ability, $changes): User {
            // Serialize authorization changes affecting either participant in a consistent order.
            $actorId = $request->user()->id;
            $users = User::query()->whereIn('id', [$actorId, $id])->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $actor = $users->get($actorId);
            $permission = $ability === 'revokeSessions' ? 'identity.sessions.revoke' : 'identity.users.manage';
            abort_unless($actor && $actor->hasPermission($permission), 403);
            $user = $users->get($id);
            abort_unless($user, 404);
            Gate::forUser($actor)->authorize($ability, $user);

            $invalidate = $ability !== 'update';
            if ($ability === 'update') {
                $role = isset($changes['role']) ? User::ROLES[$changes['role']] : $user->platform_role;
                if ($role !== $user->platform_role) {
                    abort_if($actor->is($user), 403);
                    $user->platform_role = $role;
                    $invalidate = true;
                }
                $user->name = $changes['name'] ?? $user->name;
            } elseif ($ability === 'deactivate') {
                $user->active = false;
            }
            if ($invalidate) {
                $user->session_version++;
                DB::table('sessions')->where('user_id', $id)->delete();
            }
            $user->save();
            $action = match ($ability) {
                'deactivate' => 'identity.user.deactivated',
                'revokeSessions' => 'identity.sessions.revoked',
                default => 'identity.user.updated',
            };
            AuditTrail::record($request, $action, 'platform', $id);

            return $user;
        }, 3);
    }
}
