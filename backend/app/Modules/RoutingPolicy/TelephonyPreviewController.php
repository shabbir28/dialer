<?php

declare(strict_types=1);

namespace App\Modules\RoutingPolicy;

use App\Modules\Foundation\Http\ApiResponse;
use App\Modules\Organizations\DirectoryAccess;
use Illuminate\Http\JsonResponse;

final class TelephonyPreviewController
{
    public function __invoke(TelephonyPreviewRequest $request, int $organization, TelephonyPlan $plan): JsonResponse
    {
        DirectoryAccess::scope($request->user(), $organization);
        return ApiResponse::success($request, $plan->preview($organization, $request->validated()));
    }
}
