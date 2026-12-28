<?php

declare(strict_types=1);

namespace App\Modules\Campaigns;

use App\Modules\Foundation\Http\ApiResponse;
use App\Modules\Identity\IdentityInput;
use App\Modules\Identity\User;
use App\Modules\Organizations\DirectoryAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Transfer routes: the campaign or user group a source campaign transfers its calls to. One destination per source,
 * and a destination can be taken by one source only. Only campaigns the editor can see may be used.
 */
final class CampaignTransferController
{
    public function __construct(private readonly DirectoryAccess $directory, private readonly CampaignAccess $access) {}

    public function index(Request $request, int $organization): JsonResponse
    {
        abort_unless($request->user()->hasPermission('identity.users.read'), 403);
        DirectoryAccess::scope($request->user(), $organization);
        IdentityInput::read($request, []);
        $rows = $this->access->scope(DB::table('campaign_transfer_routes')->where('organization_id', $organization), $request->user(), $organization, 'source_campaign_id')
            ->orderBy('source_campaign_id')->limit(2000)->get(['source_campaign_id', 'target_campaign_id']);

        return ApiResponse::success($request, $rows->map(fn ($row): array => [
            'source_campaign_id' => (int) $row->source_campaign_id, 'target_campaign_id' => (int) $row->target_campaign_id,
        ])->all());
    }

    public function update(Request $request, int $organization, int $source): JsonResponse
    {
        $this->authorize($request);
        $input = IdentityInput::read($request, ['target_campaign_id' => ['required', 'integer:strict', 'min:1']]);
        $target = (int) $input['target_campaign_id'];
        $result = $this->directory($request, $organization, 'campaign.transfer_route.set', function () use ($request, $organization, $source, $target): array {
            if ($source === $target) {
                throw ValidationException::withMessages(['target_campaign_id' => ['A campaign cannot transfer to itself.']]);
            }
            $live = DB::table('campaigns')->where('organization_id', $organization)->whereNull('archived_at')->whereIn('id', [$source, $target])->count();
            if ($live !== 2 || ! $this->access->allows($request->user(), $organization, $source) || ! $this->access->allows($request->user(), $organization, $target)) {
                throw ValidationException::withMessages(['target_campaign_id' => ['Choose active campaigns in this organization that you can access.']]);
            }
            $taken = DB::table('campaign_transfer_routes')->where('organization_id', $organization)->where('target_campaign_id', $target)->where('source_campaign_id', '<>', $source)->exists();
            if ($taken) {
                throw ValidationException::withMessages(['target_campaign_id' => ['This campaign already receives transfers from another campaign.']]);
            }
            DB::table('campaign_transfer_routes')->upsert([[
                'organization_id' => $organization, 'source_campaign_id' => $source, 'target_campaign_id' => $target,
                'created_by' => $request->user()->id, 'created_at' => now(), 'updated_at' => now(),
            ]], ['organization_id', 'source_campaign_id'], ['target_campaign_id', 'updated_at']);

            return ['id' => $source, 'source_campaign_id' => $source, 'target_campaign_id' => $target];
        });
        unset($result['id']);

        return ApiResponse::success($request, $result);
    }

    public function destroy(Request $request, int $organization, int $source): JsonResponse
    {
        $this->authorize($request);
        IdentityInput::read($request, []);
        $this->directory($request, $organization, 'campaign.transfer_route.removed', function () use ($request, $organization, $source): array {
            abort_unless($this->access->allows($request->user(), $organization, $source), 404);
            $removed = DB::table('campaign_transfer_routes')->where('organization_id', $organization)->where('source_campaign_id', $source)->delete();
            abort_unless($removed > 0, 404);

            return ['id' => $source];
        });

        return ApiResponse::success($request, ['source_campaign_id' => $source, 'target_campaign_id' => null]);
    }

    private function authorize(Request $request): void
    {
        $user = $request->user();
        abort_unless($user->hasPermission('identity.users.manage') || $user->hasPermission(User::CAMPAIGN_ADMIN_PERMISSION), 403);
    }

    /** @param \Closure(): array<string, mixed> $operation @return array<string, mixed> */
    private function directory(Request $request, int $organization, string $action, \Closure $operation): array
    {
        return $this->directory->change($request, $organization, $request->user()->hasPermission(User::CAMPAIGN_ADMIN_PERMISSION) ? 'view' : 'manage', $action, $operation);
    }
}
