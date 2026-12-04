<?php

declare(strict_types=1);

namespace App\Modules\Agents;

use App\Modules\Carriers\CarrierAsset;
use App\Modules\Foundation\Http\ApiResponse;
use App\Modules\Organizations\DirectoryAccess;
use App\Modules\Workspace\ConfigurationRecord;
use Illuminate\Http\JsonResponse;

final class SoftphoneController
{
    public function __invoke(SoftphoneRequest $request, int $organization): JsonResponse
    {
        DirectoryAccess::scope($request->user(), $organization);
        $endpoints = CarrierAsset::where('organization_id', $organization)
            ->where('kind', 'endpoint')->whereNull('archived_at')->select('code');
        $profile = ConfigurationRecord::where('organization_id', $organization)->where('kind', 'extension-profiles')
            ->where('fields->assigned_user_id', $request->user()->getKey())->where('fields->softphone', 'Yes')
            ->where('fields->status', 'Active')->whereNotNull('fields->number')
            ->whereIn('fields->asset_code', $endpoints)->first();
        return ApiResponse::success($request, [
            'mode' => 'simulation',
            'extension' => $profile ? ['name' => $profile->name, 'number' => $profile->fields['number']] : null,
        ]);
    }
}
