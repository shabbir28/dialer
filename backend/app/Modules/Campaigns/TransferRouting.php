<?php

declare(strict_types=1);

namespace App\Modules\Campaigns;

use Illuminate\Support\Facades\DB;

/**
 * Who a member may transfer a call to, from the Transfer page: the destination campaign or user group set for the
 * member's own user group (or, without one, for the member's campaign). Only the people assigned to that destination are
 * offered. A member who works in a campaign but whose group and campaign have no transfer route (the Transfer page says
 * "None") is offered nobody. A member with no campaign at all (a Super Admin, say) is not restricted.
 */
final class TransferRouting
{
    /** @return list<string>|null The extension numbers the member may transfer to; null when no route restricts them. */
    public static function allowedExtensions(int $organization, int $userId): ?array
    {
        $mine = DB::table('campaign_assignments as a')->join('campaigns as c', 'c.id', '=', 'a.campaign_id')
            ->where('a.organization_id', $organization)->where('a.user_id', $userId)->whereNull('c.archived_at')->get(['c.id', 'c.parent_id']);
        if ($mine->isEmpty()) {
            return null;
        }
        $routes = DB::table('campaign_transfer_routes')->where('organization_id', $organization)->pluck('target_campaign_id', 'source_campaign_id');
        // The member's own user group comes first; the campaign above it is the fallback.
        $target = null;
        foreach ($mine->filter(fn ($row): bool => $row->parent_id !== null) as $group) {
            $target ??= $routes[$group->id] ?? null;
        }
        foreach ($mine as $row) {
            $target ??= $routes[$row->id] ?? null;
            $target ??= $row->parent_id !== null ? ($routes[$row->parent_id] ?? null) : null;
        }
        if ($target === null) {
            return [];
        }
        $destination = DB::table('campaigns')->where('organization_id', $organization)->where('id', $target)->whereNull('archived_at')->first(['id', 'parent_id']);
        if ($destination === null) {
            return [];
        }
        $ids = [(int) $destination->id];
        if ($destination->parent_id === null) {
            $ids = array_merge($ids, DB::table('campaigns')->where('organization_id', $organization)->where('parent_id', $destination->id)->whereNull('archived_at')->pluck('id')->map(fn ($id): int => (int) $id)->all());
        }
        $people = DB::table('campaign_assignments')->where('organization_id', $organization)->whereIn('campaign_id', $ids)->pluck('user_id')->map(fn ($id): int => (int) $id)->unique()->values()->all();
        $profiles = DB::table('organization_memberships')->where('organization_id', $organization)->whereIn('user_id', $people ?: [0])->whereNotNull('softphone_profile_id')->pluck('softphone_profile_id')->map(fn ($id): int => (int) $id)->all();
        $numbers = [];
        foreach (DB::table('configuration_records')->where('organization_id', $organization)->where('kind', 'extension-profiles')->get(['id', 'fields']) as $row) {
            $fields = json_decode((string) $row->fields, true) ?: [];
            if ((in_array((int) ($fields['assigned_user_id'] ?? 0), $people, true) || in_array((int) $row->id, $profiles, true)) && ($fields['number'] ?? '') !== '') {
                $numbers[] = (string) $fields['number'];
            }
        }

        return array_values(array_unique($numbers));
    }

    /** @param list<array{number: string, name: string}> $rows @return list<array{number: string, name: string}> */
    public static function filter(int $organization, int $userId, array $rows): array
    {
        $allowed = self::allowedExtensions($organization, $userId);

        return $allowed === null ? $rows : array_values(array_filter($rows, fn (array $row): bool => in_array((string) $row['number'], $allowed, true)));
    }
}
