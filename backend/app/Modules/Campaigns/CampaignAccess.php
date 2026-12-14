<?php

declare(strict_types=1);

namespace App\Modules\Campaigns;

use App\Modules\Identity\User;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Support\Facades\DB;

/**
 * Campaign visibility for one member. Role permissions decide what a member can do; this decides which
 * campaigns' data they can see. Super Admin sees every campaign. Everyone else sees only the campaigns
 * assigned to them in that organization, plus every group of an assigned campaign. No assignment
 * means no campaign data.
 */
final class CampaignAccess
{
    /** @return list<int>|null Null means every campaign in the organization. */
    public function ids(User $user, int $organization): ?array
    {
        if ($user->isSuperAdmin()) {
            return null;
        }
        // Not cached: controllers can be reused between requests, and the lookup is two indexed queries.
        return $this->load($user->id, $organization);
    }

    public function allows(User $user, int $organization, int|string|null $campaign): bool
    {
        if ($campaign === null || $campaign === '') {
            return true;
        }
        $ids = $this->ids($user, $organization);
        return $ids === null || in_array((int) $campaign, $ids, true);
    }

    /** Restrict a campaigns query (or any query with a campaign column) to the member's campaigns. */
    public function scope(QueryBuilder|EloquentBuilder $query, User $user, int $organization, string $column = 'id'): QueryBuilder|EloquentBuilder
    {
        $ids = $this->ids($user, $organization);
        return $ids === null ? $query : $query->whereIn($column, $ids === [] ? [0] : $ids);
    }

    /** Give a member access to a campaign they just created, so creating never hides the new campaign. */
    public function grant(User $user, int $organization, int $campaign): void
    {
        if (!$user->isSuperAdmin()) {
            DB::table('campaign_assignments')->insertOrIgnore([
                'organization_id' => $organization, 'user_id' => $user->id, 'campaign_id' => $campaign, 'created_at' => now(),
            ]);
        }
    }

    /** @return list<int> */
    private function load(int $user, int $organization): array
    {
        $direct = DB::table('campaign_assignments as a')->join('campaigns as c', 'c.id', '=', 'a.campaign_id')
            ->where('a.organization_id', $organization)->where('c.organization_id', $organization)
            ->where('a.user_id', $user)->pluck('a.campaign_id');
        $children = $direct->isEmpty() ? collect() : DB::table('campaigns')->where('organization_id', $organization)
            ->whereIn('parent_id', $direct)->pluck('id');
        $ids = $direct->merge($children)->map(fn ($id): int => (int) $id)->unique()->values()->all();
        // The user group's Allowed Campaigns (when it was saved on the VICIdial screen and lists any) narrow the member's campaigns.
        $allowed = \App\Modules\Organizations\GroupVicidial::forMember($organization, $user)['lists']['campaigns'] ?? [];
        if ($allowed !== []) {
            $allowed = array_map('intval', $allowed);
            $inside = DB::table('campaigns')->where('organization_id', $organization)->whereIn('parent_id', $allowed)->pluck('id')->map(fn ($id): int => (int) $id)->all();
            $ids = array_values(array_intersect($ids, [...$allowed, ...$inside]));
        }

        return $ids;
    }
}
