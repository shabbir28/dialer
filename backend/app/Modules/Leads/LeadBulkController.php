<?php

declare(strict_types=1);

namespace App\Modules\Leads;

use App\Modules\Foundation\Http\ApiResponse;
use App\Modules\Organizations\DirectoryAccess;
use App\Modules\Workspace\ConfigurationRecord;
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
            $request->safe()->only(['dupcheck', 'phone_code', 'phone_length', 'usacan_check', 'state_conversion']),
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

    /** A Super Admin attests (or withdraws) that the people on a list agreed to be called; the evidence says where that is kept. */
    public function consent(LeadsRequest $request, int $organization, int $list): JsonResponse
    {
        abort_unless($request->user()->isSuperAdmin(), 403);
        $data = $this->access->change($request, $organization, 'manage', 'leads.list.consent_'.($request->validated('attested') ? 'attested' : 'withdrawn'), function () use ($request, $organization, $list): array {
            LeadList::where('organization_id', $organization)->findOrFail($list);
            $record = ListConsent::record($organization, $list) ?? new ConfigurationRecord();
            $on = (bool) $request->validated('attested');
            $record->organization_id = $organization;
            $record->kind = ListConsent::KIND;
            $record->name = (string) $list;
            $record->fields = $on
                ? ['attested' => true, 'evidence' => trim((string) $request->validated('evidence')), 'attested_by' => $request->user()->id, 'attested_at' => now()->toIso8601String()]
                : ['attested' => false, 'withdrawn_by' => $request->user()->id, 'withdrawn_at' => now()->toIso8601String()];
            $record->version = ($record->version ?? 0) + 1;
            $record->save();

            return ['id' => $list] + ListConsent::summary($record);
        });

        return ApiResponse::success($request, $data);
    }

    /** How the auto dialer works through a list: from the top as uploaded, or in random order. */
    public function dialOrder(LeadsRequest $request, int $organization, int $list): JsonResponse
    {
        $data = $this->access->change($request, $organization, 'manage', 'leads.list.dial_order', function () use ($request, $organization, $list): array {
            LeadList::where('organization_id', $organization)->findOrFail($list);
            $current = $this->preferences->read($organization, 'list', $list);
            $settings = [...(array) $current['settings'], 'pick_order' => $request->validated('order')];
            $saved = $this->preferences->save($request->user(), $organization, 'list', $list, (int) $current['version'], $settings);

            return ['id' => $list, 'order' => ((array) $saved['settings'])['pick_order'] ?? 'top'];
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

    /** Links a list to the lead vendor it was bought from, or clears the link when vendor_id is null. */
    public function vendor(LeadsRequest $request, int $organization, int $list): JsonResponse
    {
        $data = $this->access->change($request, $organization, 'manage', 'leads.list.vendor', function () use ($request, $organization, $list): array {
            LeadList::where('organization_id', $organization)->findOrFail($list);
            $current = $this->preferences->read($organization, 'list', $list);
            $settings = (array) $current['settings'];
            $vendor = $request->validated('vendor_id');
            if ($vendor === null) {
                unset($settings['vendor_id']);
            } else {
                $settings['vendor_id'] = $vendor;
            }
            $saved = $this->preferences->save($request->user(), $organization, 'list', $list, (int) $current['version'], $settings);

            return ['id' => $list, 'vendor_id' => ((array) $saved['settings'])['vendor_id'] ?? null];
        });

        return ApiResponse::success($request, $data);
    }

    /** Which feed the dialer works from: bot calls, lead files or both. Lead files until bots are connected. */
    public function source(LeadsRequest $request, int $organization): JsonResponse
    {
        DirectoryAccess::scope($request->user(), $organization);

        return ApiResponse::success($request, ['source' => $this->currentSource($organization)]);
    }

    public function setSource(LeadsRequest $request, int $organization): JsonResponse
    {
        $data = $this->access->change($request, $organization, 'manage', 'leads.source.changed', function () use ($request, $organization): array {
            $record = ConfigurationRecord::where('organization_id', $organization)->where('kind', 'dial-source')->where('name', 'default')->first()
                ?? new ConfigurationRecord();
            $record->organization_id = $organization;
            $record->kind = 'dial-source';
            $record->name = 'default';
            $record->fields = ['source' => $request->validated('source')];
            $record->version = ($record->version ?? 0) + 1;
            $record->save();

            return ['id' => $organization, 'source' => $request->validated('source')];
        });

        return ApiResponse::success($request, ['source' => $data['source']]);
    }

    /** Where this workspace's VICIdial admin lives. Only the address is kept; no VICIdial credentials are ever stored here. */
    public function vicidial(LeadsRequest $request, int $organization): JsonResponse
    {
        DirectoryAccess::scope($request->user(), $organization);

        return ApiResponse::success($request, ['url' => $this->currentVicidial($organization)]);
    }

    public function setVicidial(LeadsRequest $request, int $organization): JsonResponse
    {
        $url = $request->validated('url');
        $this->access->change($request, $organization, 'manage', 'leads.vicidial.changed', function () use ($organization, $url): array {
            $record = ConfigurationRecord::where('organization_id', $organization)->where('kind', 'vicidial-link')->where('name', 'default')->first()
                ?? new ConfigurationRecord();
            $record->organization_id = $organization;
            $record->kind = 'vicidial-link';
            $record->name = 'default';
            $record->fields = ['url' => $url];
            $record->version = ($record->version ?? 0) + 1;
            $record->save();

            return ['id' => $organization];
        });

        return ApiResponse::success($request, ['url' => $url]);
    }

    private function currentVicidial(int $organization): ?string
    {
        $url = ConfigurationRecord::where('organization_id', $organization)->where('kind', 'vicidial-link')->where('name', 'default')->first()?->fields['url'] ?? null;

        return is_string($url) && $url !== '' ? $url : null;
    }

    private function currentSource(int $organization): string
    {
        $source = ConfigurationRecord::where('organization_id', $organization)->where('kind', 'dial-source')->where('name', 'default')->first()?->fields['source'] ?? null;

        return in_array($source, ['bots', 'lead_files', 'both'], true) ? $source : 'lead_files';
    }
}
