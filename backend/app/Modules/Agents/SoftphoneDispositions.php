<?php

declare(strict_types=1);

namespace App\Modules\Agents;

use App\Modules\Workspace\ConfigurationRecord;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Validation\ValidationException;

final class SoftphoneDispositions
{
    public static function available(int $organization, bool $allowCallbacks, bool $includeCampaigns = false): Builder
    {
        $query = ConfigurationRecord::where('configuration_records.organization_id', $organization)
            ->where('configuration_records.kind', 'disposition-codes');
        if ($includeCampaigns) {
            $query->leftJoin('campaigns', function (JoinClause $join): void {
                $join->on('campaigns.organization_id', '=', 'configuration_records.organization_id')
                    ->whereRaw("campaigns.id = (configuration_records.fields->>'campaign_id')::bigint");
            })->where(fn (Builder $scope) => $scope->whereNull('fields->campaign_id')->orWhereNotNull('campaigns.id'));
        } else {
            $query->whereNull('fields->campaign_id');
        }
        if (! $allowCallbacks) {
            $query->where('fields->category', '!=', 'Callback')
                ->whereRaw("coalesce(fields->>'callback', 'No') <> 'Yes'");
        }
        return $query;
    }

    public static function snapshot(int $organization, bool $allowCallbacks, int $id, bool $includeCampaigns = false): array
    {
        $record = self::available($organization, $allowCallbacks, $includeCampaigns)
            ->lock('for share of configuration_records')->find($id, ['configuration_records.*']);
        if ($record === null) {
            throw ValidationException::withMessages(['disposition_id' => ['This disposition is no longer available for this call. Choose again.']]);
        }
        return ['id' => $record->id, 'code' => $record->fields['code'], 'label' => $record->name,
            'campaign_id' => $record->fields['campaign_id'] ?? null];
    }
}
