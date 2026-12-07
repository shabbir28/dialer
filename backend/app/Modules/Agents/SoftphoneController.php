<?php

declare(strict_types=1);

namespace App\Modules\Agents;

use App\Modules\Foundation\Http\ApiResponse;
use App\Modules\Organizations\DirectoryAccess;
use Illuminate\Http\JsonResponse;

final class SoftphoneController
{
    public function __invoke(SoftphoneRequest $request, int $organization, SoftphoneExtension $extensions): JsonResponse
    {
        DirectoryAccess::scope($request->user(), $organization, 'useSoftphone');

        return ApiResponse::success($request, [
            'mode' => 'simulation',
            'extension' => $extensions->resolve($organization, (int) $request->user()->getKey()),
        ]);
    }
}
