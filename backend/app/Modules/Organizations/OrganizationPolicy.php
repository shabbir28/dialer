<?php

declare(strict_types=1);

namespace App\Modules\Organizations;

use App\Modules\Identity\User;

final class OrganizationPolicy
{
    public function create(User $actor): bool
    {
        return $actor->hasPermission("organizations.create") &&
            (!$actor->currentAccessToken() || $actor->tokenCan("organizations.create"));
    }

    public function view(User $actor, Organization $organization): bool
    {
        return $this->allows($actor, $organization, ["owner", "manager", "viewer"], "organizations.read");
    }

    public function useSoftphone(User $actor, Organization $organization): bool
    {
        return $this->allows($actor, $organization, ['owner', 'manager', 'viewer'], 'softphone.read');
    }

    public function manage(User $actor, Organization $organization): bool
    {
        return $this->allows($actor, $organization, ["owner", "manager"], "organizations.manage");
    }

    public function own(User $actor, Organization $organization): bool
    {
        return $this->allows($actor, $organization, ["owner"], "organizations.manage");
    }

    private function allows(User $actor, Organization $organization, array $roles, string $ability): bool
    {
        if (!$actor->hasPermission($ability) || ($actor->currentAccessToken() && !$actor->tokenCan($ability))) {
            return false;
        }

        return $organization->members()->whereKey($actor->getKey())->wherePivotIn("role", $roles)->exists();
    }
}
