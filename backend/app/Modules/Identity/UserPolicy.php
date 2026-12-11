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
        if ($role === 'super_admin') {
            return $actor->isSuperAdmin() && $this->manage($actor);
        }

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

    /** Super Admin assigns anyone; an Admin assigns the agent and custom-role users they are allowed to create. */
    public function assignCampaigns(User $actor, User $target): bool
    {
        return $target->active && ($this->manage($actor)
            || ($actor->hasPermission('identity.users.create_custom') && ($target->platform_role === 'agent' || $target->platform_role_id !== null)));
    }

    public function update(User $actor, User $target): bool
    {
        return $this->manage($actor) && $target->active;
    }

    public function deactivate(User $actor, User $target): bool
    {
        return $this->update($actor, $target) && ! $actor->is($target) && ! $target->isSuperAdmin();
    }

    /** Never yourself and never a Super Admin. Unlike editing, a deactivated account can be deleted too. */
    public function delete(User $actor, User $target): bool
    {
        return $this->manage($actor) && ! $actor->is($target) && ! $target->isSuperAdmin() && $target->deleted_at === null;
    }

    /** Full user management, or the narrower right to suspend and resume accounts. */
    private function moderate(User $actor): bool
    {
        return $this->manage($actor) || $actor->hasPermission('identity.users.suspend');
    }

    public function suspend(User $actor, User $target): bool
    {
        return $this->moderate($actor) && $target->active && ! $actor->is($target) && ! $target->isSuperAdmin()
            && $target->suspended_at === null && UserLevels::for($actor) > UserLevels::for($target);
    }

    public function resume(User $actor, User $target): bool
    {
        return $this->moderate($actor) && $target->suspended_at !== null && ! $actor->is($target) && UserLevels::for($actor) > UserLevels::for($target);
    }

    /** A manager clears anyone's factor; a role holding only the reset permission clears people below their own level. */
    public function resetTwoFactor(User $actor, User $target): bool
    {
        if ($this->manage($actor)) {
            return $target->active;
        }

        return $actor->hasPermission('identity.users.reset_two_factor') && $target->active && ! $actor->is($target)
            && ! $target->isSuperAdmin() && UserLevels::for($actor) > UserLevels::for($target);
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
