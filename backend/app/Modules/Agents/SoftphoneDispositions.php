<?php

declare(strict_types=1);

namespace App\Modules\Agents;

use App\Modules\Workspace\ConfigurationRecord;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Validation\ValidationException;

final class SoftphoneDispositions
{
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
            $query->where(fn (Builder $scope) => $scope->whereNull('fields->campaign_id')
                ->orWhereRaw("(configuration_records.fields->>'campaign_id')::bigint in (".implode(',', $ids).')')
                ->orWhereRaw('('.implode(' or ', array_map(static fn (int $id): string => "configuration_records.fields->'campaign_ids' @> '[{$id}]'::jsonb", $ids)).')'));
        } else {
            $query->whereNull('fields->campaign_id');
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
