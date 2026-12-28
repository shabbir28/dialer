<?php

declare(strict_types=1);

namespace App\Modules\Identity;

use App\Modules\Foundation\Http\ApiRequest;
use App\Modules\Organizations\Organization;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Filters and extra columns for the user directory list. The visibility scope is applied before any of this. */
final class UserDirectory
{
    public static function rules(): array
    {
        return ApiRequest::paginationRules() + [
            'search' => ['sometimes', 'string', 'max:100'],
            'role' => ['sometimes', 'string', 'regex:/\A(?:super_admin|admin|agent|auditor|custom(?::[1-9][0-9]{0,17})?)\z/D'],
            'level' => ['sometimes', 'integer', 'between:1,8'],
            'status' => ['sometimes', 'in:active,suspended,inactive'],
            'two_factor' => ['sometimes', 'in:yes,no'],
            'organization_id' => ['sometimes', 'integer', 'min:1'],
            'team_id' => ['sometimes', 'integer', 'min:1'],
        ];
    }

    public static function apply(Builder $query, Request $request, User $actor, array $filters): Builder
    {
        if (isset($filters['search'])) {
            $like = '%'.addcslashes($filters['search'], '\\%_').'%';
            $query->where(fn (Builder $q) => $q->where('users.name', 'ilike', $like)->orWhere('users.email', 'ilike', $like));
        }
        if (isset($filters['role'])) {
            $role = $filters['role'];
            if (str_starts_with($role, 'custom')) {
                $query->where('users.platform_role', 'custom');
                if (str_contains($role, ':')) {
                    $query->where('users.platform_role_id', (int) substr($role, 7));
                }
            } else {
                $query->where('users.platform_role', $role === 'auditor' ? 'auditor' : (User::ROLES[$role] ?? $role));
            }
        }
        if (isset($filters['level'])) {
            $query->whereRaw('coalesce(users.user_level, '.UserLevels::defaultSql().') = ?', [(int) $filters['level']]);
        }
        match ($filters['status'] ?? null) {
            'suspended' => $query->whereNotNull('users.suspended_at'),
            'inactive' => $query->where('users.active', false)->whereNull('users.suspended_at'),
            'active' => $query->where('users.active', true)->whereNull('users.suspended_at'),
            default => null,
        };
        match ($filters['two_factor'] ?? null) {
            'yes' => $query->whereNotNull('users.two_factor_confirmed_at'),
            'no' => $query->whereNull('users.two_factor_confirmed_at'),
            default => null,
        };
        if (isset($filters['organization_id']) || isset($filters['team_id'])) {
            // Only workspaces the actor belongs to can be used as a filter.
            $query->whereIn('users.id', DB::table('organization_memberships as f')->select('f.user_id')
                ->whereIn('f.organization_id', Organization::visibleTo($actor)->select('o.id'))
                ->when(isset($filters['organization_id']), fn ($q) => $q->where('f.organization_id', (int) $filters['organization_id']))
                ->when(isset($filters['team_id']), fn ($q) => $q->where('f.team_id', (int) $filters['team_id'])));
        }

        return $query;
    }

    /**
     * One user row for the list: the summary plus last sign-in, two-factor state and visible workspaces and groups.
     *
     * @param  iterable<User>  $users
     * @return array<int, array<string, mixed>>
     */
    public static function rows(iterable $users, User $actor): array
    {
        $users = collect($users);
        $ids = $users->pluck('id')->all();
        $last = DB::table('login_events')->whereIn('user_id', $ids)->where('outcome', 'success')->groupBy('user_id')
            ->selectRaw('user_id, max(created_at) as at')->pluck('at', 'user_id');
        $memberships = DB::table('organization_memberships as m')
            ->join('organizations as o', 'o.id', '=', 'm.organization_id')
            ->leftJoin('organization_teams as t', fn ($join) => $join->on('t.organization_id', '=', 'm.organization_id')->on('t.id', '=', 'm.team_id'))
            ->whereIn('m.user_id', $ids)->whereIn('m.organization_id', Organization::visibleTo($actor)->select('o.id'))
            ->orderBy('o.name')->get(['m.user_id', 'o.id as organization_id', 'o.name as organization', 't.id as team_id', 't.name as team'])->groupBy('user_id');

        $numbers = self::numbers($ids, Organization::visibleTo($actor)->pluck('o.id')->all());

        return $users->map(fn (User $user) => [
            ...$user->summary(),
            'receives_queue_calls' => (bool) $user->receives_queue_calls,
            'inbound_answer' => (string) ($user->inbound_answer ?? 'direct'),
            'dids' => $numbers[$user->id] ?? [],
            'two_factor' => $user->two_factor_confirmed_at !== null,
            'last_login_at' => isset($last[$user->id]) ? \Illuminate\Support\Carbon::parse($last[$user->id])->toISOString() : null,
            'memberships' => ($memberships[$user->id] ?? collect())->map(fn ($row) => [
                'organization_id' => (int) $row->organization_id, 'organization' => $row->organization,
                'team_id' => $row->team_id === null ? null : (int) $row->team_id, 'team' => $row->team,
            ])->values()->all(),
        ])->all();
    }

    /**
     * The inbound numbers each user answers: the numbers of their group, and numbers routed to the extension assigned to them.
     * Name first, then the number. Only workspaces the actor can see are read.
     *
     * @param  list<int>  $userIds
     * @param  list<int>  $organizations
     * @return array<int, list<array{id: int, name: string, number: string, via: string}>>
     */
    private static function numbers(array $userIds, array $organizations): array
    {
        if ($userIds === [] || $organizations === []) {
            return [];
        }
        $destinations = DB::table('inbound_destinations')->whereIn('organization_id', $organizations)->where('kind', 'did')->where('status', 'approved')
            ->get(['id', 'name', 'code'])->keyBy('id');
        $entry = fn (object $row, string $via): array => ['id' => (int) $row->id, 'name' => (string) $row->name, 'number' => substr((string) $row->code, 4), 'via' => $via];
        $found = [];
        $groups = DB::table('organization_memberships as m')->join('organization_teams as t', fn ($j) => $j->on('t.organization_id', '=', 'm.organization_id')->on('t.id', '=', 'm.team_id'))
            ->whereIn('m.user_id', $userIds)->whereIn('m.organization_id', $organizations)->where('t.active', true)->get(['m.user_id', 't.did_ids']);
        foreach ($groups as $row) {
            foreach (json_decode((string) $row->did_ids, true) ?: [] as $id) {
                if (isset($destinations[$id])) {
                    $found[(int) $row->user_id][(int) $id] = $entry($destinations[$id], 'group');
                }
            }
        }
        $owner = [];
        foreach (DB::table('configuration_records')->whereIn('organization_id', $organizations)->where('kind', 'extension-profiles')->whereNull('deleted_at')->get(['id', 'fields']) as $line) {
            $assigned = (json_decode((string) $line->fields, true) ?: [])['assigned_user_id'] ?? null;
            if (is_int($assigned) && in_array($assigned, $userIds, true)) {
                $owner[(int) $line->id] = $assigned;
            }
        }
        if ($owner !== []) {
            foreach (DB::table('configuration_records')->whereIn('organization_id', $organizations)->where('kind', 'did-preferences')->whereNull('deleted_at')->get(['name', 'fields']) as $preference) {
                $fields = json_decode((string) $preference->fields, true) ?: [];
                $user = ($fields['route_type'] ?? null) === 'extension' ? ($owner[(int) ($fields['route_id'] ?? 0)] ?? null) : null;
                if ($user !== null && ($fields['active'] ?? true) !== false && isset($destinations[(int) $preference->name])) {
                    $found[$user][(int) $preference->name] ??= $entry($destinations[(int) $preference->name], 'extension');
                }
            }
        }

        return array_map(static fn (array $list): array => array_values($list), $found);
    }
}
