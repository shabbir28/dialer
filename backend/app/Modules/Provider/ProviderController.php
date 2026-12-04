<?php

declare(strict_types=1);

namespace App\Modules\Provider;

use App\Modules\Foundation\Http\ApiResponse;
use App\Modules\Foundation\Http\ProbeRequest;
use App\Modules\Organizations\DirectoryAccess;
use Illuminate\Http\JsonResponse;

final class ProviderController
{
    public function __invoke(ProbeRequest $request, int $organization, ProviderRead $provider): JsonResponse
    {
        DirectoryAccess::scope($request->user(), $organization);
        return ApiResponse::success($request, $provider->snapshot($organization));
    }
}
