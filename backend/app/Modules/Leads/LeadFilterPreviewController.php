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
        $rules = $request->validated('rules');
        LeadFilterRules::validate($rules, 'rules');
        return ApiResponse::success($request, [
            'list_id' => $list->id,
            'matched' => $filters->count($organization, $list, $rules),
        ]);
    }
}
