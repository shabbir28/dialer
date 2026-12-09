<?php

declare(strict_types=1);

namespace App\Modules\Identity;

final class UserPolicy
{
    public function manageNetworkAccess(User $actor): bool
    {
        return $actor->active && $actor->isSuperAdmin();
    }

    public function viewAny(User $actor): bool
    {
        return $actor->hasPermission('identity.users.read');
    }

    public function create(User $actor): bool
    {
        return $this->manage($actor) || $actor->hasPermission('identity.users.create_custom');
    }

    public function createWithRole(User $actor, string $role): bool
    {
        return $this->manage($actor)
            || ($actor->hasPermission('identity.users.create_custom') && ($role === 'agent' || str_starts_with($role, 'custom:')));
    }

    public function manage(User $actor): bool
    {
        return $actor->hasPermission('identity.users.manage');
    }

    public function viewRoles(User $actor): bool
    {
        return $actor->hasPermission('identity.roles.read');
    }

    public function manageRoles(User $actor): bool
    {
        return $actor->hasPermission('identity.roles.manage');
    }

    public function update(User $actor, User $target): bool
    {
        return $this->manage($actor) && $target->active;
    }

    public function deactivate(User $actor, User $target): bool
    {
        return $this->update($actor, $target) && ! $actor->is($target);
    }

    public function revokeSessions(User $actor, User $target): bool
    {
        return $actor->hasPermission('identity.sessions.revoke') && $target->active;
    }

    public function readAudit(User $actor): bool
    {
        return $actor->hasPermission('identity.audit.read');
    }
}
