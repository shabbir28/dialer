<?php

declare(strict_types=1);

namespace App\Modules\Amd;

use App\Modules\Foundation\Http\ApiResponse;
use App\Modules\Organizations\DirectoryAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The AMD module: the setup checklist and the two checks that call AMDY.IO. */
final class AmdController
{
    public function __construct(private readonly AmdSetup $setup) {}

    public function index(Request $request, int $organization): JsonResponse
    {
        DirectoryAccess::scope($request->user(), $organization);

        return ApiResponse::success($request, $this->setup->status($organization));
    }

    public function run(Request $request, int $organization, string $step): JsonResponse
    {
        DirectoryAccess::scope($request->user(), $organization);
        abort_unless($request->user()->hasPermission('monitoring.manage', $organization) && in_array($step, ['register', 'connect'], true), 403);
        $this->setup->run($organization, (int) $request->user()->getKey(), $step);

        return ApiResponse::success($request, $this->setup->status($organization));
    }

    public function dialplan(Request $request, int $organization): JsonResponse
    {
        DirectoryAccess::scope($request->user(), $organization);
        abort_unless($request->user()->hasPermission('monitoring.manage', $organization), 403);
        $confirmed = $request->validate(['confirmed' => ['required', 'boolean:strict']])['confirmed'];
        $this->setup->confirmDialplan($organization, (int) $request->user()->getKey(), $confirmed);

        return ApiResponse::success($request, $this->setup->status($organization));
    }
}
