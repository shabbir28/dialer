<?php

declare(strict_types=1);

namespace App\Modules\Agents;

use App\Modules\Carriers\CarrierAsset;
use App\Modules\Workspace\ConfigurationRecord;

/** The member's active, softphone-enabled extension inside one organization. */
final class SoftphoneExtension
{
    public function resolve(int $organization, int $user): ?array
    {
        $endpoints = CarrierAsset::where('organization_id', $organization)
            ->where('kind', 'endpoint')->whereNull('archived_at')->select('code');
        $profile = ConfigurationRecord::where('organization_id', $organization)->where('kind', 'extension-profiles')
            ->where('fields->assigned_user_id', $user)->where('fields->softphone', 'Yes')
            ->where('fields->status', 'Active')->whereNotNull('fields->number')
            ->whereIn('fields->asset_code', $endpoints)->first();

        return $profile ? ['name' => $profile->name, 'number' => $profile->fields['number']] : null;
    }
}
