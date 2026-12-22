<?php

declare(strict_types=1);

namespace App\Modules\Agents;

use App\Modules\Campaigns\CampaignAccess;
use App\Modules\Identity\User;
use App\Modules\Workspace\ConfigurationRecord;
use Illuminate\Support\Facades\DB;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Validation\ValidationException;

final class SoftphoneDispositions
{
    /**
     * The campaigns whose own dispositions a member is offered. A disposition added to a whole campaign serves the campaign and
     * all its groups; one added to a group serves that group only. So a member assigned to a group gets that group's and its
     * campaign's dispositions, and a member assigned to a whole campaign gets that campaign's, not those of its groups.
     *
     * @return list<int>
     */
    public static function campaignsFor(CampaignAccess $access, User $user, int $organization): array
    {
        $visible = $access->ids($user, $organization) ?? [];
        if ($visible === []) {
            return [];
        }
        $direct = DB::table('campaign_assignments')->where('organization_id', $organization)->where('user_id', $user->getKey())
            ->whereIn('campaign_id', $visible)->pluck('campaign_id')->map(fn ($id): int => (int) $id)->all();
        $parents = $direct === [] ? [] : DB::table('campaigns')->where('organization_id', $organization)->whereIn('id', $direct)
            ->whereNotNull('parent_id')->pluck('parent_id')->map(fn ($id): int => (int) $id)->all();

        return array_values(array_unique([...$direct, ...$parents]));
    }

    /** @param list<int>|null $campaigns the campaigns whose own dispositions (from their VICIdial statuses) are offered too */
    public static function available(int $organization, bool $allowCallbacks, bool $includeCampaigns = false, ?array $campaigns = null): Builder
    {
        $query = ConfigurationRecord::where('configuration_records.organization_id', $organization)
            ->where('configuration_records.kind', 'disposition-codes');
        if ($includeCampaigns) {
            $query->leftJoin('campaigns', function (JoinClause $join): void {
                $join->on('campaigns.organization_id', '=', 'configuration_records.organization_id')
                    ->whereRaw("campaigns.id = (configuration_records.fields->>'campaign_id')::bigint");
            })->where(fn (Builder $scope) => $scope->whereNull('fields->campaign_id')->orWhereNotNull('campaigns.id'));
        } elseif ($campaigns) {
            $ids = array_map('intval', $campaigns);
            // A disposition is offered when it is shared, belongs to one of the member's campaigns, or lists one of them as an extra campaign.
            // A Do not call disposition is offered in every campaign: an agent must always be able to stop a number being called again.
            $query->where(fn (Builder $scope) => $scope->whereNull('fields->campaign_id')->orWhere('fields->category', 'Do not call')
                ->orWhereRaw("(configuration_records.fields->>'campaign_id')::bigint in (".implode(',', $ids).')')
                ->orWhereRaw('('.implode(' or ', array_map(static fn (int $id): string => "configuration_records.fields->'campaign_ids' @> '[{$id}]'::jsonb", $ids)).')'));
        } else {
            $query->where(fn (Builder $scope) => $scope->whereNull('fields->campaign_id')->orWhere('fields->category', 'Do not call'));
        }
        if (! $allowCallbacks) {
            $query->where('fields->category', '!=', 'Callback')
                ->whereRaw("coalesce(fields->>'callback', 'No') <> 'Yes'");
        }
        return $query;
    }

    /** @param list<int>|null $campaigns */
    public static function snapshot(int $organization, bool $allowCallbacks, int $id, bool $includeCampaigns = false, ?array $campaigns = null): array
    {
        $record = self::available($organization, $allowCallbacks, $includeCampaigns, $campaigns)
            ->lock('for share of configuration_records')->find($id, ['configuration_records.*']);
        if ($record === null) {
            throw ValidationException::withMessages(['disposition_id' => ['This disposition is no longer available for this call. Choose again.']]);
        }
        return ['id' => $record->id, 'code' => $record->fields['code'], 'label' => $record->name,
            'campaign_id' => $record->fields['campaign_id'] ?? null];
    }
}
