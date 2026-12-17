<?php

declare(strict_types=1);

namespace App\Modules\Identity;

/**
 * VICIdial-compatible user levels. A level is a label and a ceiling for who may change whom; it grants nothing by
 * itself. What a user can actually do still comes from the platform role, organization role and policies.
 */
final class UserLevels
{
    /** The highest level: the Super Admin. */
    public const SUPER = 8;

    /** One level per working role: 1 Agent, 2-3 Team Lead, 4 QA, 5 Campaign Admin, 6 Operations Admin, 7 Admin, 8 Super Admin. */
    public const NAMES = [
        1 => 'Agent', 2 => 'Team Lead', 3 => 'Team Lead', 4 => 'QA', 5 => 'Campaign Admin', 6 => 'Operations Admin', 7 => 'Admin', 8 => 'Super Admin',
    ];

    /** Levels whose role is a custom role, found by name (its key): QA, Campaign Admin and Operations Admin. */
    public const NAMED_ROLES = [4 => 'qa', 5 => 'campaign admin', 6 => 'operations admin'];

    /** SQL for the level a user has when none was stored, from the stored platform role. */
    public static function defaultSql(string $alias = 'users'): string
    {
        return "CASE {$alias}.platform_role WHEN 'admin' THEN 8 WHEN 'operator' THEN 7 WHEN 'auditor' THEN 4 WHEN 'agent' THEN 1 ELSE 2 END";
    }

    public static function for(User $user): int
    {
        if ($user->isSuperAdmin()) {
            return self::SUPER;
        }

        if ($user->user_level === null && ($user->isTeamLead() || $user->isAgent())) {
            // The level saved on the VICIdial user screen, while it still matches the role.
            return $user->userLevel();
        }

        return $user->user_level ?? match (true) {
            $user->platform_role === 'operator' => 7,
            $user->platform_role === 'auditor' => 4,
            $user->isAgent() => 1,
            default => 2,
        };
    }

    public static function name(int $level): string
    {
        return self::NAMES[$level];
    }

    /** Super Admin may set any level. Everyone else may only manage people below their own level, up to one below it. */
    public static function mayAssign(User $actor, User $target, int $level): bool
    {
        if ($actor->isSuperAdmin()) {
            return true;
        }
        $own = self::for($actor);

        return ! $actor->is($target) && self::for($target) < $own && $level < $own;
    }

    public static function status(User $user): string
    {
        return $user->suspended_at !== null ? 'suspended' : ($user->active ? 'active' : 'inactive');
    }
}
