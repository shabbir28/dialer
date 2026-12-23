<?php

declare(strict_types=1);

namespace App\Modules\Carriers;

use App\Modules\Foundation\Http\ApiResponse;
use Illuminate\Http\Request;
use App\Modules\Organizations\DirectoryAccess;
use Illuminate\Http\JsonResponse;

final class TrunkHealthController
{
    public function __invoke(Request $request, int $organization, TrunkHealth $health): JsonResponse
    {
        DirectoryAccess::scope($request->user(), $organization);

        return ApiResponse::success($request, ['trunks' => $health->trunks($organization), 'errors' => $health->errors($organization), 'checked_at' => now()->utc()->toISOString()])
            ->header('Cache-Control', 'no-store');
    }
}
