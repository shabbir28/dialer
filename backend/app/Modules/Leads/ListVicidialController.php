<?php

declare(strict_types=1);

namespace App\Modules\Leads;

use App\Modules\Campaigns\CampaignAccess;
use App\Modules\Foundation\Http\ApiResponse;
use App\Modules\Organizations\DirectoryAccess;
use App\Modules\Workspace\ConfigurationRecord;
use Illuminate\Http\JsonResponse;

/** The VICIdial Modify List screen: its settings, the "reset lead called status" action and the statistics tables. */
final class ListVicidialController
{
    public function __construct(private readonly DirectoryAccess $access, private readonly ListStats $stats) {}

    public function show(ListVicidialRequest $request, int $organization, int $list): JsonResponse
    {
        DirectoryAccess::scope($request->user(), $organization);
        $this->listIn($request, $organization, $list);

        return ApiResponse::success($request, ['sections' => ListVicidial::sections()] + ListVicidial::view($organization, $list));
    }

    public function update(ListVicidialRequest $request, int $organization, int $list): JsonResponse
    {
        $data = $this->access->change($request, $organization, 'manage', 'list.vicidial.updated', function () use ($request, $organization, $list): array {
            $this->listIn($request, $organization, $list);
            $record = ListVicidial::record($organization, $list);
            abort_unless(($record?->version ?? 0) === $request->integer('expected_version'), 409);
            $record ??= new ConfigurationRecord();
            $fields = $record->fields ?? [];
            foreach ($request->validated('settings') as $key => $value) {
                $fields[$key] = (string) $value;
            }
            $record->organization_id = $organization;
            $record->kind = 'list-vicidial';
            $record->name = (string) $list;
            $record->fields = $fields;
            $record->version = ($record->version ?? 0) + 1;
            $record->save();

            return ['id' => $list];
        });

        return ApiResponse::success($request, ['sections' => ListVicidial::sections()] + ListVicidial::view($organization, $data['id']));
    }

    /** "Reset Lead-Called-Status for this list": every lead counts as not called again; its call history stays. */
    public function reset(ListVicidialRequest $request, int $organization, int $list): JsonResponse
    {
        $this->access->change($request, $organization, 'manage', 'list.vicidial.reset', function () use ($request, $organization, $list): array {
            $this->listIn($request, $organization, $list);
            $record = ListVicidial::record($organization, $list) ?? new ConfigurationRecord();
            $record->organization_id = $organization;
            $record->kind = 'list-vicidial';
            $record->name = (string) $list;
            $record->fields = array_merge($record->fields ?? [], ['reset_at' => now()->toIso8601String()]);
            $record->version = ($record->version ?? 0) + 1;
            $record->save();

            return ['id' => $list];
        });

        return ApiResponse::success($request, ListVicidial::view($organization, $list));
    }

    public function stats(ListVicidialRequest $request, int $organization, int $list): JsonResponse
    {
        DirectoryAccess::scope($request->user(), $organization);
        $campaign = $this->listIn($request, $organization, $list);

        return ApiResponse::success($request, $this->stats->read($organization, $list, $campaign));
    }

    /** The campaign a list is linked to; a list of a campaign outside the member's access is treated as missing. */
    private function listIn(ListVicidialRequest $request, int $organization, int $list): ?int
    {
        LeadList::where('organization_id', $organization)->findOrFail($list);
        $campaign = ConfigurationRecord::where('organization_id', $organization)->where('kind', 'list-preferences')
            ->where('name', (string) $list)->value('fields->campaign_id');
        abort_unless(app(CampaignAccess::class)->allows($request->user(), $organization, $campaign), 404);

        return $campaign === null ? null : (int) $campaign;
    }
}
