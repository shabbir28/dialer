<?php

declare(strict_types=1);

namespace App\Modules\Campaigns;

use App\Modules\Foundation\Http\ApiResponse;
use App\Modules\Identity\IdentityInput;
use App\Modules\Identity\User;
use Illuminate\Support\Facades\Gate;
use App\Modules\Organizations\DirectoryAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Assign members to campaigns. An editor only sees and changes assignments for campaigns they can see
 * themselves; assignments to other campaigns are left untouched.
 */
final class CampaignAssignmentController
{
    public function __construct(private readonly DirectoryAccess $directory, private readonly CampaignAccess $access) {}

    public function index(Request $request, int $organization): JsonResponse
    {
        abort_unless($request->user()->hasPermission('identity.users.read'), 403);
        DirectoryAccess::scope($request->user(), $organization);
        IdentityInput::read($request, []);
        $rows = $this->access->scope(DB::table('campaign_assignments as a')->join('campaigns as c', 'c.id', '=', 'a.campaign_id')
            ->where('a.organization_id', $organization)->where('c.organization_id', $organization)->whereNull('c.archived_at'),
            $request->user(), $organization, 'c.id')
            ->orderBy('a.user_id')->orderBy('c.name')->limit(5000)
            ->get(['a.user_id', 'a.campaign_id', 'c.name as campaign_name', 'c.parent_id']);

        return ApiResponse::success($request, $rows->map(fn ($row): array => [
            'user_id' => (int) $row->user_id, 'campaign_id' => (int) $row->campaign_id,
            'campaign_name' => $row->campaign_name, 'parent_id' => $row->parent_id === null ? null : (int) $row->parent_id,
        ])->all());
    }

    public function update(Request $request, int $organization, int $user): JsonResponse
    {
        $target = User::find($user);
        abort_unless($target && Gate::forUser($request->user())->allows('assignCampaigns', $target), $target ? 403 : 404);
        $input = IdentityInput::read($request, [
            'campaign_ids' => ['present', 'array', 'list', 'max:200'],
            'campaign_ids.*' => ['required', 'integer:strict', 'min:1', 'distinct'],
        ]);
        $result = $this->directory->change($request, $organization, $request->user()->hasPermission(User::CAMPAIGN_ADMIN_PERMISSION) ? 'view' : 'manage', 'campaign.assignments.updated',
            function () use ($request, $organization, $user, $input): array {
                abort_unless(DB::table('organization_memberships')->where('organization_id', $organization)->where('user_id', $user)->exists(), 404);
                $wanted = array_values(array_unique($input['campaign_ids']));
                $live = DB::table('campaigns')->where('organization_id', $organization)->whereNull('archived_at')->whereIn('id', $wanted ?: [0])->pluck('id')->map(fn ($id): int => (int) $id)->all();
                $visible = array_filter($wanted, fn (int $id): bool => in_array($id, $live, true) && $this->access->allows($request->user(), $organization, $id));
                if (count($visible) !== count($wanted)) {
                    throw ValidationException::withMessages(['campaign_ids' => ['Choose active campaigns in this organization that you can access.']]);
                }
                // Replace only what the editor can see; keep assignments to campaigns outside their access.
                $managed = $this->access->scope(DB::table('campaign_assignments')->where('organization_id', $organization)->where('user_id', $user),
                    $request->user(), $organization, 'campaign_id');
                $managed->whereNotIn('campaign_id', $wanted ?: [0])->delete();
                DB::table('campaign_assignments')->insertOrIgnore(array_map(fn (int $id): array => [
                    'organization_id' => $organization, 'user_id' => $user, 'campaign_id' => $id, 'created_at' => now(),
                ], $wanted));
                // The campaigns' own auto dialer queues follow who works in which campaign.
                DB::afterCommit(static fn () => app(\App\Modules\Agents\ExtensionRouting::class)->sync());
                $all = DB::table('campaign_assignments')->where('organization_id', $organization)->where('user_id', $user)
                    ->orderBy('campaign_id')->pluck('campaign_id')->map(fn ($id): int => (int) $id)->all();
                return ['id' => $user, 'user_id' => $user, 'campaign_ids' => $all];
            });
        unset($result['id']);

        return ApiResponse::success($request, $result);
    }
}
