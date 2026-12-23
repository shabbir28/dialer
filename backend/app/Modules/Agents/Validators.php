<?php

declare(strict_types=1);

namespace App\Modules\Agents;

use Illuminate\Support\Facades\DB;

/**
 * A validator is an agent who works in a user group called Validators. Validators never get leads from the list (they only receive
 * calls that other agents transfer to them), and they are not offered agents or Super Admins as transfer targets.
 */
final class Validators
{
    /** @return list<int> users of the workspace who belong to a Validators user group */
    public static function ids(int $organization): array
    {
        return DB::table('campaign_assignments as a')->join('campaigns as c', 'c.id', '=', 'a.campaign_id')
            ->where('a.organization_id', $organization)->whereNotNull('c.parent_id')->whereNull('c.archived_at')->where('c.name', 'ilike', '%validator%')
            ->pluck('a.user_id')->map(fn ($id): int => (int) $id)->unique()->values()->all();
    }

    public static function is(int $organization, int $user): bool
    {
        return in_array($user, self::ids($organization), true);
    }

    /** @return list<string> extension numbers a validator may not transfer to: those of agents and Super Admins */
    public static function hiddenExtensions(int $organization): array
    {
        $owners = DB::table('users')->whereIn('platform_role', ['agent', 'admin'])->pluck('id')->map(fn ($id): int => (int) $id)->all();
        // A Super Admin who picked an unassigned line holds it through their membership, not through the line's own owner.
        $picked = DB::table('organization_memberships')->where('organization_id', $organization)->whereIn('user_id', $owners ?: [0])->whereNotNull('softphone_profile_id')->pluck('softphone_profile_id')->map(fn ($id): int => (int) $id)->all();
        $numbers = [];
        foreach (DB::table('configuration_records')->where('organization_id', $organization)->where('kind', 'extension-profiles')->get(['id', 'fields']) as $row) {
            $fields = json_decode((string) $row->fields, true) ?: [];
            if ((in_array((int) ($fields['assigned_user_id'] ?? 0), $owners, true) || in_array((int) $row->id, $picked, true)) && ($fields['number'] ?? '') !== '') {
                $numbers[] = (string) $fields['number'];
            }
        }

        return $numbers;
    }
}
