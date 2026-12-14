<?php

declare(strict_types=1);

namespace App\Modules\Identity;

/**
 * VICIdial-compatible user levels. A level is a label and a ceiling for who may change whom; it grants nothing by
 * itself. What a user can actually do still comes from the platform role, organization role and policies.
 */
final class UserLevels
{
    public const NAMES = [
        1 => 'Outbound Agent', 2 => 'Inbound Agent', 3 => 'Closer / Verifier', 4 => 'Team Leader', 5 => 'Supervisor',
        6 => 'Campaign Manager', 7 => 'Operations Manager', 8 => 'Administrator', 9 => 'Super Admin',
    ];

    /** SQL for the level a user has when none was stored, from the stored platform role. */
    public static function defaultSql(string $alias = 'users'): string
    {
        return "CASE {$alias}.platform_role WHEN 'admin' THEN 9 WHEN 'operator' THEN 8 WHEN 'auditor' THEN 7 WHEN 'agent' THEN 1 ELSE 4 END";
    }

    public static function for(User $user): int
    {
        if ($user->isSuperAdmin()) {
            return 9;
        }

        if ($user->user_level === null && ($user->isTeamLead() || $user->isAgent())) {
            // The level saved on the VICIdial user screen, while it still matches the role.
            return $user->userLevel();
        }

        return $user->user_level ?? match (true) {
            $user->platform_role === 'operator' => 8,
            $user->platform_role === 'auditor' => 7,
            $user->isAgent() => 1,
            default => 4,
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
