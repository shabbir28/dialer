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
            'level' => ['sometimes', 'integer', 'between:1,9'],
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

        return $users->map(fn (User $user) => [
            ...$user->summary(),
            'two_factor' => $user->two_factor_confirmed_at !== null,
            'last_login_at' => isset($last[$user->id]) ? \Illuminate\Support\Carbon::parse($last[$user->id])->toISOString() : null,
            'memberships' => ($memberships[$user->id] ?? collect())->map(fn ($row) => [
                'organization_id' => (int) $row->organization_id, 'organization' => $row->organization,
                'team_id' => $row->team_id === null ? null : (int) $row->team_id, 'team' => $row->team,
            ])->values()->all(),
        ])->all();
    }
}
