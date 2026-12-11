<?php

declare(strict_types=1);

namespace App\Modules\Identity;

use App\Modules\Carriers\InventoryProfiles;
use App\Modules\Organizations\DirectoryAccess;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

final class UserAdmin
{
    public function __construct(private readonly InventoryProfiles $extensions) {}

    public function create(Request $request, array $values): User
    {
        try {
            return DB::transaction(function () use ($request, $values): User {
                $actor = User::query()->lockForUpdate()->findOrFail($request->user()->id);
                Gate::forUser($actor)->authorize('createWithRole', [User::class, $values['role']]);
                $assignment = PlatformRole::assignment($values['role']);
                $organization = null;
                $extension = $values['extension_id'] ?? null;
                $team = $values['team_id'] ?? null;
                if ($team !== null && $values['role'] !== 'agent') {
                    throw ValidationException::withMessages(['team_id' => ['Choose the Agent role to set a user group during creation.']]);
                }
                if ($values['role'] === 'agent' || $assignment['platform_role_id'] !== null || $extension !== null) {
                    if (! isset($values['organization_id'])) {
                        throw ValidationException::withMessages(['organization_id' => ['Choose a workspace for this user.']]);
                    }
                    $organization = DirectoryAccess::scope($actor, $values['organization_id'], 'manage', true);
                    if ($team !== null && !$organization->teams()->whereKey($team)->exists()) {
                        throw ValidationException::withMessages(['team_id' => ['Choose a user group in this workspace.']]);
                    }
                    if ($extension !== null) {
                        abort_unless($actor->hasPermission('carriers.manage', $organization->id), 403);
                        abort_unless($actor->hasPermission('organizations.read', $organization->id), 403);
                    }
                } elseif (isset($values['organization_id'])) {
                    throw ValidationException::withMessages(['organization_id' => ['Choose Agent, a custom Softphone role or an extension to set a workspace.']]);
                }
                if (isset($values['level']) && ! $actor->isSuperAdmin() && $values['level'] >= UserLevels::for($actor)) {
                    throw ValidationException::withMessages(['level' => ['Choose a level below your own.']]);
                }
                $user = User::create(['name' => $values['name'], 'email' => $values['email'],
                    'password' => $values['password'], ...$assignment])->forceFill(['user_level' => $values['level'] ?? null]);
                $user->save();
                $user->refresh();
                AuditTrail::record($request, 'identity.user.created', 'platform', $user->id);
                if ($organization !== null) {
                    $organization->members()->attach($user->id, ['role' => 'viewer', 'team_id' => $team]);
                    AuditTrail::record($request, 'membership.created', 'organization:'.$organization->id, $user->id);
                    if ($extension !== null) {
                        $this->extensions->assignAvailableExtension($organization->id, $extension, $user);
                        AuditTrail::record($request, 'configuration.extension-profiles.updated', 'organization:'.$organization->id, $extension);
                    }
                }

                return $user;
            }, 3);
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
                if (isset($changes['role'])) {
                    $assignment = PlatformRole::assignment($changes['role']);
                    if ($assignment['platform_role'] !== $user->platform_role || $assignment['platform_role_id'] !== $user->platform_role_id) {
                        abort_if($actor->is($user), 403);
                        $user->fill($assignment);
                        $invalidate = true;
                    }
                }
                $user->name = $changes['name'] ?? $user->name;
                if (isset($changes['level']) && $changes['level'] !== UserLevels::for($user)) {
                    if (! UserLevels::mayAssign($actor, $user, $changes['level'])) {
                        throw ValidationException::withMessages(['level' => ['You can only set levels below your own, for people below your level.']]);
                    }
                    abort_if($user->isSuperAdmin(), 422, 'The Super Admin level is fixed.');
                    $user->user_level = $changes['level'];
                    AuditTrail::record($request, 'identity.user.level.changed', 'platform', $id);
                }
            } elseif ($ability === 'suspend' || $ability === 'resume') {
                $user->suspended_at = $ability === 'suspend' ? now() : null;
                $invalidate = $ability === 'suspend';
            } elseif ($ability === 'deactivate') {
                $user->active = false;
            } elseif ($ability === 'delete') {
                // The row stays for history; access, workspaces, campaigns and the address are released.
                $user->active = false;
                $user->deleted_at = now();
                $user->email = 'deleted-'.$user->id.'-'.now()->format('YmdHis').'@deleted.invalid';
                DB::table('campaign_assignments')->where('user_id', $id)->delete();
                DB::table('organization_memberships')->where('user_id', $id)->delete();
                DB::table('chat_conversations')->where('user_id', $id)->delete();
                DB::table('personal_access_tokens')->where('tokenable_type', User::class)->where('tokenable_id', $id)->delete();
            }
            if ($invalidate) {
                $user->session_version++;
                DB::table('sessions')->where('user_id', $id)->delete();
            }
            $user->save();
            $action = match ($ability) {
                'deactivate' => 'identity.user.deactivated',
                'suspend' => 'identity.user.suspended',
                'resume' => 'identity.user.resumed',
                'delete' => 'identity.user.deleted',
                'revokeSessions' => 'identity.sessions.revoked',
                default => 'identity.user.updated',
            };
            AuditTrail::record($request, $action, 'platform', $id);

            return $user;
        }, 3);
    }
}
