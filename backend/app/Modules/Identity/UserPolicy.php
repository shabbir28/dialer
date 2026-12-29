<?php

declare(strict_types=1);

namespace App\Modules\Identity;

use Illuminate\Support\Facades\DB;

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
        return $this->manage($actor) || $actor->hasPermission('identity.users.create_custom') || $actor->hasPermission(User::CAMPAIGN_ADMIN_PERMISSION);
    }

    public function createWithRole(User $actor, string $role): bool
    {
        if ($role === 'super_admin') {
            return $actor->isSuperAdmin() && $this->manage($actor);
        }

        return $this->manage($actor)
            || ($actor->hasPermission('identity.users.create_custom') && ($role === 'agent' || str_starts_with($role, 'custom:')))
            || ($actor->hasPermission(User::CAMPAIGN_ADMIN_PERMISSION) && in_array($role, ['agent', 'team_lead'], true));
    }

    public function manage(User $actor): bool
    {
        return $actor->hasPermission('identity.users.manage');
    }

    /** A Campaign Admin looks after the Team Leads and agents who share one of their campaigns. */
    public function oversees(User $actor, User $target): bool
    {
        return $actor->hasPermission(User::CAMPAIGN_ADMIN_PERMISSION) && ! $actor->is($target) && ($target->isAgent() || $target->isTeamLead())
            && DB::table('campaign_assignments as theirs')->join('campaign_assignments as mine', fn ($join) => $join
                ->on('mine.campaign_id', '=', 'theirs.campaign_id')->on('mine.organization_id', '=', 'theirs.organization_id'))
                ->where('mine.user_id', $actor->getKey())->where('theirs.user_id', $target->getKey())->exists();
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
        return $target->active && (! $target->isSuperAdmin() || $actor->isSuperAdmin()) && ($this->manage($actor)
            || ($actor->hasPermission('identity.users.create_custom') && ($target->platform_role === 'agent' || $target->platform_role_id !== null))
            || ($actor->hasPermission(User::CAMPAIGN_ADMIN_PERMISSION) && ($target->isAgent() || $target->isTeamLead())));
    }

    /** Everyone can be edited except a Super Admin, whom only a Super Admin may change. */
    public function update(User $actor, User $target): bool
    {
        return ($this->manage($actor) || $this->leads($actor, $target) || $this->oversees($actor, $target) || $this->administers($actor, $target)) && $target->active
            && (! $target->isSuperAdmin() || $actor->isSuperAdmin());
    }

    /** An Admin (adds and edits people) edits everybody and never a Super Admin. */
    public function administers(User $actor, User $target): bool
    {
        return $actor->hasPermission('identity.users.create_custom') && ! $actor->hasPermission(User::CAMPAIGN_ADMIN_PERMISSION) && ! $target->isSuperAdmin();
    }

    /** Only a Super Admin reads back a password, and never through any other permission. */
    public function revealPassword(User $actor, User $target): bool
    {
        return $actor->active && $actor->isSuperAdmin() && $target->deleted_at === null;
    }

    /** A Team Lead looks after the agents (and custom Softphone users) who share one of the Team Lead's campaigns. */
    public function leads(User $actor, User $target): bool
    {
        return $actor->isTeamLead() && $actor->hasPermission('identity.users.manage_team') && ! $actor->is($target)
            && ($target->isAgent() || $target->isCustomRole())
            && DB::table('campaign_assignments as theirs')->join('campaign_assignments as mine', fn ($join) => $join
                ->on('mine.campaign_id', '=', 'theirs.campaign_id')->on('mine.organization_id', '=', 'theirs.organization_id'))
                ->where('mine.user_id', $actor->getKey())->where('theirs.user_id', $target->getKey())->exists();
    }

    public function deactivate(User $actor, User $target): bool
    {
        return $this->update($actor, $target) && ! $actor->is($target) && ! $target->isSuperAdmin();
    }

    /** Never yourself and never a Super Admin. Unlike editing, a deactivated account can be deleted too. */
    public function delete(User $actor, User $target): bool
    {
        return ($this->manage($actor) || $this->leads($actor, $target) || $this->oversees($actor, $target)) && ! $actor->is($target) && ! $target->isSuperAdmin() && $target->deleted_at === null;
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
        return ($actor->hasPermission('identity.sessions.revoke') || $this->leads($actor, $target) || $this->oversees($actor, $target)) && $target->active
            && (! $target->isSuperAdmin() || $actor->isSuperAdmin());
    }

    public function readAudit(User $actor): bool
    {
        return $actor->hasPermission('identity.audit.read');
    }
}
