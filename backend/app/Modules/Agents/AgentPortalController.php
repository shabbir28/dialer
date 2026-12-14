<?php

declare(strict_types=1);

namespace App\Modules\Agents;

use App\Modules\Foundation\Http\ApiResponse;
use App\Modules\Organizations\DirectoryAccess;
use Illuminate\Http\JsonResponse;

final class AgentPortalController
{
    public function __construct(private readonly AgentDialerPolicy $dialer) {}

    public function show(AgentPortalRequest $request, int $organization): JsonResponse
    {
        DirectoryAccess::scope($request->user(), $organization, 'useSoftphone');

        return ApiResponse::success($request, $this->dialer->state($organization, $request->user()));
    }

    public function presence(AgentPortalRequest $request, int $organization): JsonResponse
    {
        $state = $this->dialer->setPaused($organization, $request->user(), $request->validated('paused'), $request->validated('pause_code'));

        return ApiResponse::success($request, $state);
    }

    public function action(AgentPortalRequest $request, int $organization): JsonResponse
    {
        $actor = $request->user();
        DirectoryAccess::scope($actor, $organization, 'useSoftphone');
        $state = $this->dialer->state($organization, $actor);
        $action = $request->validated('action');
        $this->dialer->authorize($state, $action);
        abort_if($state['paused'] && in_array($action, ['manual_dial', 'inbound_calls'], true), 409);

        return ApiResponse::success($request, ['mode' => 'simulation', 'action' => $action]);
    }
}
