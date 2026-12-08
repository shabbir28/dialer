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
        $line = $extensions->resolve($organization, $request->user());

        return ApiResponse::success($request, [
            'mode' => 'simulation',
            'extension' => $line ? SoftphoneExtension::summary($line) : null,
            'paused' => $state['paused'],
            'can_pause' => in_array('pause', $state['permissions'], true),
        ]);
    }

    public function select(SoftphoneRequest $request, int $organization, DirectoryAccess $directory,
        SoftphoneExtension $extensions, InventoryProfiles $inventory): JsonResponse
    {
        $personalSelection = $request->user()->isSuperAdmin();
        $result = $directory->change($request, $organization, $personalSelection ? 'useSoftphone' : 'manage', 'softphone.extension.selected',
            function () use ($organization, $request, $extensions, $inventory, $personalSelection): array {
                $id = $request->validated('extension_id');
                if ($personalSelection) {
                    $extensions->selectWorkspaceLine($organization, $request->user(), $id, $request->validated('previous_id'));
                } else {
                    $extensions->switchAssignment($organization, $request->user(), $id, $request->validated('previous_id'), $inventory);
                }
                return ['id' => $id];
            });
        return ApiResponse::success($request, $result);
    }

    public function choices(SoftphoneRequest $request, int $organization, SoftphoneExtension $extensions): JsonResponse
    {
        DirectoryAccess::scope($request->user(), $organization, 'useSoftphone');
        $page = $extensions->activeProfiles($organization)->orderBy('id')->paginate($request->integer('per_page', 25));
        return ApiResponse::page($request, $page, SoftphoneExtension::summary(...));
    }

    public function presence(SoftphoneRequest $request, int $organization): JsonResponse
    {
        $state = $this->dialer->setPaused($organization, $request->user(), $request->validated('paused'));
        return ApiResponse::success($request, ['paused' => $state['paused']]);
    }
}
