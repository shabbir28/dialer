<?php

declare(strict_types=1);

namespace App\Modules\Carriers;

use App\Modules\Foundation\Http\ApiResponse;
use App\Modules\Organizations\DirectoryAccess;
use App\Modules\Workspace\ConfigurationRecord;
use Illuminate\Http\JsonResponse;

final class TrunkPreviewController
{
    public function __invoke(TrunkPreviewRequest $request, int $organization, int $record): JsonResponse
    {
        DirectoryAccess::scope($request->user(), $organization);
        $asset = CarrierAsset::where('organization_id', $organization)->where('kind', 'carrier')->findOrFail($record);
        $profile = ConfigurationRecord::where('organization_id', $organization)->where('kind', 'sip-profiles')
            ->where('fields->asset_code', $asset->code)->first();
        $fields = $profile?->fields ?? [];
        $digits = $request->validated('digits');
        $free = isset($fields['used_channels']) ? max(0, $fields['channel_limit'] - $fields['used_channels']) : null;
        $reason = match (true) {
            $asset->archived_at !== null => 'archived',
            $profile === null => 'unconfigured',
            $fields['status'] !== 'ready' => $fields['status'] === 'draining' ? 'draining' : 'disabled',
            !TrunkRoutingRules::allows($fields, $digits, $request->validated('lead', [])) => 'routing_filter',
            $free === null => 'capacity_unknown',
            $free === 0 => 'no_free_channels',
            default => 'eligible',
        };
        return ApiResponse::success($request, [
            'source' => 'simulation',
            'reason' => $reason,
            'version' => $profile?->version,
            'free_channels' => $free,
            'planned_digits' => $reason === 'eligible' ? ($fields['tech_prefix'] ?? '').$digits : null,
        ]);
    }
}
