<?php

declare(strict_types=1);

namespace App\Modules\Leads;

use App\Modules\Foundation\Http\ApiResponse;
use App\Modules\Organizations\DirectoryAccess;
use App\Modules\Workspace\ResourcePreferences;
use Illuminate\Http\JsonResponse;

final class LeadBulkController
{
    public function __construct(
        private readonly DirectoryAccess $access,
        private readonly LeadBulkImport $imports,
        private readonly ResourcePreferences $preferences,
    ) {}

    /** Loads pasted or file-mapped phone numbers; preview reports what would happen and changes nothing. */
    public function bulk(LeadsRequest $request, int $organization, int $list): JsonResponse
    {
        $apply = $request->validated('mode') === 'apply';
        $run = fn () => $this->imports->run(
            LeadList::where('organization_id', $organization)->findOrFail($list),
            $request->validated('rows'),
            $apply,
            (bool) $request->validated('allow_duplicates', false),
            $request->validated('provenance'),
        );
        if ($apply) {
            $report = $this->access->change($request, $organization, 'manage', 'leads.bulk_import.applied', $run);
        } else {
            DirectoryAccess::scope($request->user(), $organization, 'manage');
            $report = $run();
        }

        return ApiResponse::success($request, $report);
    }

    /** Switches a list on or off for dialing. Only active lists feed the agents' auto dialer. */
    public function activate(LeadsRequest $request, int $organization, int $list): JsonResponse
    {
        $data = $this->access->change($request, $organization, 'manage', 'leads.list.activation', function () use ($request, $organization, $list): array {
            LeadList::where('organization_id', $organization)->findOrFail($list);
            $current = $this->preferences->read($organization, 'list', $list);
            $settings = [...(array) $current['settings'], 'active' => (bool) $request->validated('active')];
            $saved = $this->preferences->save($request->user(), $organization, 'list', $list, (int) $current['version'], $settings);

            return ['id' => $list, 'active' => ((array) $saved['settings'])['active'] ?? false];
        });

        return ApiResponse::success($request, $data);
    }

    /** Puts a list on a campaign, or takes it off one when campaign_id is null. */
    public function campaign(LeadsRequest $request, int $organization, int $list): JsonResponse
    {
        $data = $this->access->change($request, $organization, 'manage', 'leads.list.campaign', function () use ($request, $organization, $list): array {
            LeadList::where('organization_id', $organization)->findOrFail($list);
            $current = $this->preferences->read($organization, 'list', $list);
            $settings = (array) $current['settings'];
            $campaign = $request->validated('campaign_id');
            if ($campaign === null) {
                unset($settings['campaign_id']);
            } else {
                $settings['campaign_id'] = $campaign;
            }
            $saved = $this->preferences->save($request->user(), $organization, 'list', $list, (int) $current['version'], $settings);

            return ['id' => $list, 'campaign_id' => ((array) $saved['settings'])['campaign_id'] ?? null];
        });

        return ApiResponse::success($request, $data);
    }
}
