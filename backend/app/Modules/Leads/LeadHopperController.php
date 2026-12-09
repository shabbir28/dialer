<?php

declare(strict_types=1);

namespace App\Modules\Leads;

use App\Modules\Campaigns\Campaign;
use App\Modules\Foundation\Http\ApiResponse;
use App\Modules\Organizations\DirectoryAccess;
use App\Modules\Provider\ProviderRead;
use App\Modules\Provider\ProviderUnavailable;
use Illuminate\Http\JsonResponse;

final class LeadHopperController
{
    public function __construct(private ProviderRead $provider) {}

    public function __invoke(LeadsRequest $request, int $organization): JsonResponse
    {
        DirectoryAccess::scope($request->user(),$organization);
        foreach (['campaigns.read','monitoring.read'] as $permission) {
            abort_unless($request->user()->hasPermission($permission,$organization),403);
        }
        try {
            $snapshot = $this->provider->snapshot($organization);
        } catch (ProviderUnavailable) {
            $snapshot = [];
        }
        $observed = collect($snapshot['campaigns'] ?? [])->keyBy('provider_id');
        $campaigns = [];
        $entries = [];
        $visible = app(\App\Modules\Campaigns\CampaignAccess::class)->scope(Campaign::where('organization_id',$organization)->whereNull('archived_at'), $request->user(), $organization);
        foreach ($visible->orderBy('name')->get(['id','name','provider_key']) as $campaign) {
            $providerId = 'mock:'.$organization.':'.$campaign->provider_key;
            $queue = $observed->has($providerId) ? $this->provider->campaignOperations($organization,$providerId) : null;
            $campaigns[] = ['id'=>$campaign->id,'name'=>$campaign->name,'mapped'=>isset($queue['hopper'])];
            foreach ($queue['hopper'] ?? [] as $lead) {
                $entries[] = ['campaign_id'=>$campaign->id,'subject'=>$lead['subject'],'status'=>$lead['status']];
            }
        }
        return ApiResponse::success($request,[
            'source'=>'synthetic','observed_at'=>$snapshot['as_of'] ?? null,'campaigns'=>$campaigns,'entries'=>$entries,
        ]);
    }
}
