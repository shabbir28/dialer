<?php

declare(strict_types=1);

namespace App\Modules\Leads;

use App\Modules\Foundation\Http\ApiResponse;
use App\Modules\Organizations\DirectoryAccess;
use Illuminate\Http\JsonResponse;

final class LeadFilterPreviewController
{
    public function __invoke(LeadFilterPreviewRequest $request, int $organization, LeadFilterRules $filters): JsonResponse
    {
        DirectoryAccess::scope($request->user(), $organization);
        $list = LeadList::where('organization_id', $organization)->findOrFail($request->integer('list_id'));
        $campaign = \App\Modules\Workspace\ConfigurationRecord::where('organization_id', $organization)->where('kind', 'list-preferences')
            ->where('name', (string) $list->id)->value('fields->campaign_id');
        abort_unless(app(\App\Modules\Campaigns\CampaignAccess::class)->allows($request->user(), $organization, $campaign), 404);
        $rules = $request->validated('rules');
        LeadFilterRules::validate($rules, 'rules');
        return ApiResponse::success($request, [
            'list_id' => $list->id,
            'matched' => $filters->count($organization, $list, $rules),
        ]);
    }
}
