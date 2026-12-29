<?php

declare(strict_types=1);

namespace App\Modules\Identity;

use App\Modules\Agents\SoftphoneDids;
use App\Modules\Foundation\Http\ApiResponse;
use App\Modules\Organizations\DirectoryAccess;
use App\Modules\Workspace\ConfigurationRecord;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * The numbers each person has, for the Users table: the inbound numbers that ring the person's extension and the outbound number
 * (the extension's caller ID). Only people the viewer may see in the directory are listed.
 */
final class UserDidsController
{
    public function update(Request $request, int $organization, int $user, UserDidChange $change): JsonResponse
    {
        $input = \Illuminate\Support\Facades\Validator::make($request->all(), ['inbound_did' => ['sometimes', 'nullable', 'string', 'max:20'], 'outbound_did' => ['sometimes', 'nullable', 'string', 'max:20']])->validate();
        $target = User::query()->visibleInIdentityDirectory($request->user())->whereNull('deleted_at')->findOrFail($user);
        $result = $change->change($request, $organization, $target, $input);

        return ApiResponse::success($request, ['user_id' => $user, 'inbound' => array_map(SoftphoneDids::display(...), $result['inbound']), 'outbound' => $result['outbound'] === null ? null : SoftphoneDids::display($result['outbound'])]);
    }

    public function __invoke(Request $request, int $organization): JsonResponse
    {
        $viewer = $request->user();
        DirectoryAccess::scope($viewer, $organization);

        $profiles = ConfigurationRecord::where('organization_id', $organization)->where('kind', 'extension-profiles')->whereNotNull('fields->assigned_user_id')->get();
        $routes = ConfigurationRecord::where('organization_id', $organization)->where('kind', 'did-preferences')->where('fields->route_type', 'extension')->get()
            ->filter(fn (ConfigurationRecord $row): bool => ($row->fields['active'] ?? true) !== false);
        $numbers = DB::table('inbound_destinations')->where('organization_id', $organization)->where('kind', 'did')->where('status', 'approved')
            ->whereIn('id', $routes->pluck('name')->map(fn ($id): int => (int) $id)->all())->pluck('code', 'id');
        $inboundBy = [];
        foreach ($routes as $route) {
            $code = $numbers[(int) $route->name] ?? null;
            if ($code !== null && SoftphoneDids::national(substr((string) $code, 4)) !== '') {
                $inboundBy[(int) ($route->fields['route_id'] ?? 0)][] = SoftphoneDids::national(substr((string) $code, 4));
            }
        }
        $visible = User::query()->visibleInIdentityDirectory($viewer)->whereIn('id', $profiles->pluck('fields.assigned_user_id')->map(fn ($id): int => (int) $id)->all())->pluck('id')->flip();
        $rows = [];
        foreach ($profiles as $profile) {
            $user = (int) $profile->fields['assigned_user_id'];
            if (! isset($visible[$user])) {
                continue;
            }
            $outbound = SoftphoneDids::national((string) ($profile->fields['caller_id'] ?? ''));
            $inbound = array_values(array_unique($inboundBy[$profile->id] ?? []));
            $rows[$user] ??= ['user_id' => $user, 'extension' => (string) ($profile->fields['number'] ?? ''), 'inbound' => [], 'outbound' => null];
            $rows[$user]['inbound'] = array_values(array_unique([...$rows[$user]['inbound'], ...array_map(SoftphoneDids::display(...), $inbound)]));
            $rows[$user]['outbound'] ??= $outbound === '' ? null : SoftphoneDids::display($outbound);
        }

        return ApiResponse::success($request, array_values($rows));
    }
}
