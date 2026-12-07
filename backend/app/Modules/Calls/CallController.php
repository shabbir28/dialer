<?php

declare(strict_types=1);

namespace App\Modules\Calls;

use App\Modules\CallControl\CallActionController;
use App\Modules\Foundation\Http\ApiResponse;
use App\Modules\Organizations\DirectoryAccess;
use Illuminate\Http\JsonResponse;

final class CallController
{
    public function __construct(
        private readonly DirectoryAccess $access,
        private readonly CallHistory $history,
    ) {}

    public function index(CallRequest $request, int $organization): JsonResponse
    {
        DirectoryAccess::scope($request->user(), $organization);
        $page = CallRecord::where("organization_id", $organization)
            ->when($request->routeIs('key.calls.index'), fn ($q) => $q->where('state', 'active'))
            ->orderByDesc("last_event_at")
            ->orderByDesc("id")
            ->paginate($request->integer("per_page", 25));
        return ApiResponse::page($request, $page, fn(CallRecord $row) => $row->summary());
    }

    public function show(CallRequest $request, int $organization, string $call): JsonResponse
    {
        DirectoryAccess::scope($request->user(), $organization);
        $record = CallActionController::findCall($organization, $call);
        abort_if($request->routeIs('key.calls.show') && $record->state !== 'active', 404);
        return ApiResponse::success($request, $this->history->detail($record));
    }

    public function replay(CallRequest $request, int $organization): JsonResponse
    {
        $result = $this->access->change(
            $request,
            $organization,
            "manage",
            "calls.fixture_replayed",
            fn() => $this->history->replay($organization, $request->validated("scenario")),
        );
        return ApiResponse::success($request, $result);
    }
}
