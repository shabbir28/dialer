<?php

declare(strict_types=1);

namespace App\Modules\Workspace;

use App\Modules\Foundation\Http\ApiResponse;
use App\Modules\Organizations\DirectoryAccess;
use Illuminate\Http\JsonResponse;

final class DashboardKpisController
{
    public function __invoke(DashboardKpisRequest $request, int $organization, DashboardKpis $kpis): JsonResponse
    {
        $actor = $request->user();
        DirectoryAccess::scope($actor, $organization);

        return ApiResponse::success($request, $kpis->read($actor, $organization, $request->validated('campaign_id'),
            $request->validated('range', 'today'), $request->validated('from'), $request->validated('to')));
    }
}
