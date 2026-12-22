<?php

declare(strict_types=1);

namespace App\Modules\Identity;

use App\Modules\Organizations\Organization;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * A new Super Admin, or someone made a Super Admin, owns the workspaces of the person who did it, so their dashboard and
 * screens open on a workspace straight away. Workspaces the actor is not a member of stay out of reach.
 */
final class SuperAdminWorkspaces
{
    /** The Super Admin joins each of the actor's workspaces as an owner; a membership they already had becomes an owner's. */
    public static function join(Request $request, User $actor, int $userId): void
    {
        foreach (Organization::visibleTo($actor)->orderBy('o.id')->pluck('o.id') as $workspace) {
            $changed = DB::table('organization_memberships')->insertOrIgnore(['organization_id' => $workspace, 'user_id' => $userId, 'role' => 'owner'])
                + DB::table('organization_memberships')->where('organization_id', $workspace)->where('user_id', $userId)->where('role', '<>', 'owner')->update(['role' => 'owner']);
            if ($changed > 0) {
                AuditTrail::record($request, 'membership.created', 'organization:'.$workspace, $userId);
            }
        }
    }
}
