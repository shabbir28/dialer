<?php

declare(strict_types=1);

namespace App\Modules\Identity;

final class UserPolicy
{
    public function viewAny(User $actor): bool
    {
        return $actor->hasPermission('identity.users.read');
    }

    public function create(User $actor): bool
    {
        return $actor->hasPermission('identity.users.manage');
    }

    public function update(User $actor, User $target): bool
    {
        return $actor->hasPermission('identity.users.manage') && $target->active;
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
