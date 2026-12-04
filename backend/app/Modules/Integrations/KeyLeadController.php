<?php

declare(strict_types=1);

namespace App\Modules\Integrations;

use App\Modules\Foundation\Http\ApiResponse;
use App\Modules\Leads\LeadController;
use App\Modules\Leads\LeadList;
use App\Modules\Leads\LeadRecord;
use App\Modules\Leads\LeadsRequest;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;

final class KeyLeadController
{
    public function __construct(private readonly LeadController $leads) {}

    private function rows(int $organization): Builder
    {
        return LeadRecord::where('organization_id', $organization)->whereIn('list_id',
            LeadList::select('id')->where('organization_id', $organization));
    }

    public function records(LeadsRequest $request, int $organization): JsonResponse
    {
        return ApiResponse::page($request, $this->rows($organization)->orderBy('id')->paginate($request->integer('per_page', 25)));
    }

    public function show(LeadsRequest $request, int $organization, int $lead): JsonResponse
    {
        return ApiResponse::success($request, $this->rows($organization)->findOrFail($lead)->toArray());
    }

    public function createRecord(LeadsRequest $request, int $organization): JsonResponse
    {
        return $this->leads->createRecord($request, $organization, $request->integer('list_id'));
    }

    public function edit(LeadsRequest $request, int $organization, int $lead): JsonResponse
    {
        $row = $this->rows($organization)->findOrFail($lead);
        return $this->leads->edit($request, $organization, (int) $row->list_id, $lead);
    }

    public function archiveRecord(LeadsRequest $request, int $organization, int $lead): JsonResponse
    {
        $row = $this->rows($organization)->findOrFail($lead);
        return $this->leads->archiveRecord($request, $organization, (int) $row->list_id, $lead);
    }
}
