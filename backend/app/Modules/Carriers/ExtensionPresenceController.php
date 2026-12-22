<?php

declare(strict_types=1);

namespace App\Modules\Carriers;

use App\Modules\Agents\SoftphoneExtension;
use App\Modules\Foundation\Http\ApiResponse;
use App\Modules\Organizations\DirectoryAccess;
use App\Modules\Workspace\ConfigurationRecord;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Live state of every extension for the Extensions inventory: whether its owner is signed in on the browser phone (SIP) and
 * what the owner is doing now (presence). Read-only; nothing is sent to the call server.
 */
final class ExtensionPresenceController
{
    public function __invoke(Request $request, int $organization, SoftphoneExtension $extensions): JsonResponse
    {
        DirectoryAccess::scope($request->user(), $organization);
        $numbers = ConfigurationRecord::where('organization_id', $organization)->where('kind', 'extension-profiles')->get(['fields'])
            ->map(fn (ConfigurationRecord $row): string => (string) ($row->fields['number'] ?? ''))->filter()->unique()->values()->all();
        $states = $numbers === [] ? [] : $extensions->presence($organization, $numbers);

        return ApiResponse::success($request, ['extensions' => (object) $states, 'checked_at' => now()->utc()->toISOString()])
            ->header('Cache-Control', 'no-store');
    }
}
