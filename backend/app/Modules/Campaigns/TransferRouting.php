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
        $route = self::route($organization, $userId);
        if ($route === null) {
            return null;
        }

        return $route === false ? [] : array_values(array_unique(array_map(fn (array $line): string => $line[0], $route['lines'])));
    }

    /**
     * The campaign (or user group) the member transfers to, and the one agent of it a campaign transfer goes to: of the agents who are
     * signed in, not paused and not on a call, the one who has been Ready the longest. Null when the member has no transfer route.
     *
     * @param list<array{number: string, name: string}> $directory
     * @return array{name: string, free: int, next: array{number: string, name: string, waiting_seconds: int}|null}|null
     */
    public static function campaign(int $organization, int $userId, \App\Modules\Agents\SoftphoneExtension $extensions, array $directory, string $mine): ?array
    {
        $route = self::route($organization, $userId);
        if (! is_array($route)) {
            return null;
        }
        $lines = array_values(array_filter($route['lines'], fn (array $line): bool => $line[0] !== $mine));
        $status = $extensions->presence($organization, array_values(array_unique(array_column($lines, 0))));
        $readySince = DB::table('organization_memberships')->where('organization_id', $organization)
            ->whereIn('user_id', array_column($lines, 1) ?: [0])->pluck('agent_status_at', 'user_id');
        $names = array_column($directory, 'name', 'number');
        $free = [];
        foreach ($lines as [$number, $user]) {
            if (($status[$number] ?? 'offline') === 'available' && isset($names[$number]) && ! isset($free[$number])) {
                $since = $readySince[$user] ?? null;
                $free[$number] = $since === null ? 0 : max(0, (int) \Carbon\Carbon::parse($since)->diffInSeconds(now(), false));
            }
        }
        $next = null;
        foreach ($free as $number => $seconds) {
            $number = (string) $number;
            if ($next === null || $seconds > $next['waiting_seconds'] || ($seconds === $next['waiting_seconds'] && strcmp($number, $next['number']) < 0)) {
                $next = ['number' => $number, 'name' => (string) $names[$number], 'waiting_seconds' => $seconds];
            }
        }

        return ['name' => $route['name'], 'free' => count($free), 'next' => $next];
    }

    /**
     * The member's transfer route: null when nothing restricts them (no campaign), false when their campaign has no route, otherwise
     * the destination's name and its people's extension lines (extension number and user id).
     *
     * @return array{name: string, lines: list<array{0: string, 1: int}>}|false|null
     */
    private static function route(int $organization, int $userId): array|false|null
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
            return false;
        }
        $destination = DB::table('campaigns')->where('organization_id', $organization)->where('id', $target)->whereNull('archived_at')->first(['id', 'parent_id', 'name']);
        if ($destination === null) {
            return false;
        }
        $ids = [(int) $destination->id];
        if ($destination->parent_id === null) {
            $ids = array_merge($ids, DB::table('campaigns')->where('organization_id', $organization)->where('parent_id', $destination->id)->whereNull('archived_at')->pluck('id')->map(fn ($id): int => (int) $id)->all());
        }
        $people = DB::table('campaign_assignments')->where('organization_id', $organization)->whereIn('campaign_id', $ids)->pluck('user_id')->map(fn ($id): int => (int) $id)->unique()->values()->all();
        $memberOf = DB::table('organization_memberships')->where('organization_id', $organization)->whereIn('user_id', $people ?: [0])->whereNotNull('softphone_profile_id')
            ->pluck('user_id', 'softphone_profile_id')->map(fn ($id): int => (int) $id)->all();
        $lines = [];
        foreach (DB::table('configuration_records')->where('organization_id', $organization)->where('kind', 'extension-profiles')->get(['id', 'fields']) as $row) {
            $fields = json_decode((string) $row->fields, true) ?: [];
            $number = (string) ($fields['number'] ?? '');
            $owner = (int) ($fields['assigned_user_id'] ?? 0);
            if ($number === '') {
                continue;
            }
            if (in_array($owner, $people, true)) {
                $lines[] = [$number, $owner];
            }
            if (isset($memberOf[(int) $row->id])) {
                $lines[] = [$number, $memberOf[(int) $row->id]];
            }
        }

        return ['name' => (string) $destination->name, 'lines' => $lines];
    }

    /** @param list<array{number: string, name: string}> $rows @return list<array{number: string, name: string}> */
    public static function filter(int $organization, int $userId, array $rows): array
    {
        $allowed = self::allowedExtensions($organization, $userId);

        return $allowed === null ? $rows : array_values(array_filter($rows, fn (array $row): bool => in_array((string) $row['number'], $allowed, true)));
    }
}
