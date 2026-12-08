<?php

declare(strict_types=1);

namespace App\Modules\Agents;

use App\Modules\Carriers\InventoryProfiles;
use App\Modules\Foundation\Http\ApiResponse;
use App\Modules\Organizations\DirectoryAccess;
use Illuminate\Http\JsonResponse;

final class SoftphoneController
{
    public function __construct(private readonly AgentDialerPolicy $dialer) {}

    public function __invoke(SoftphoneRequest $request, int $organization, SoftphoneExtension $extensions): JsonResponse
    {
        DirectoryAccess::scope($request->user(), $organization, 'useSoftphone');
        $state = $this->dialer->state($organization, $request->user());

        return ApiResponse::success($request, [
            'mode' => 'simulation',
            'extension' => $extensions->resolve($organization, (int) $request->user()->getKey()),
            'paused' => $state['paused'],
            'can_pause' => in_array('pause', $state['permissions'], true),
        ]);
    }

    public function select(SoftphoneRequest $request, int $organization, DirectoryAccess $directory,
        SoftphoneExtension $extensions, InventoryProfiles $inventory): JsonResponse
    {
        $result = $directory->change($request, $organization, 'manage', 'softphone.extension.selected',
            function () use ($organization, $request, $extensions, $inventory): array {
                $id = $request->validated('extension_id');
                $extensions->switchAssignment($organization, $request->user(), $id, $request->validated('previous_id'), $inventory);
                return ['id' => $id];
            });
        return ApiResponse::success($request, $result);
    }

    public function presence(SoftphoneRequest $request, int $organization): JsonResponse
    {
        $state = $this->dialer->setPaused($organization, $request->user(), $request->validated('paused'));
        return ApiResponse::success($request, ['paused' => $state['paused']]);
    }
}
