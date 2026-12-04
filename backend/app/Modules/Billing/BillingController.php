<?php

declare(strict_types=1);

namespace App\Modules\Billing;

use App\Modules\Calls\CallRecord;
use App\Modules\Carriers\CarrierAsset;
use App\Modules\Foundation\Http\ApiResponse;
use App\Modules\Organizations\DirectoryAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

final class BillingController
{
    public function __construct(private readonly DirectoryAccess $access) {}

    public function rates(BillingRequest $request, int $organization): JsonResponse
    {
        DirectoryAccess::scope($request->user(), $organization);
        return ApiResponse::page($request, DB::table('billing_rates')->where('organization_id',$organization)
            ->orderByDesc('effective_at')->orderByDesc('id')->paginate($request->integer('per_page',25)));
    }

    public function addRate(BillingRequest $request, int $organization): JsonResponse
    {
        $record = $this->access->change($request,$organization,'manage','billing.rate.created',function () use ($request,$organization): array {
            $this->carrier($organization, $request->integer('carrier_id'));
            $id = DB::table('billing_rates')->insertGetId([...$request->validated(),'organization_id'=>$organization,'author_id'=>$request->user()->id]);
            return (array) DB::table('billing_rates')->find($id);
        });
        return ApiResponse::success($request,$record,201);
    }

    public function entries(BillingRequest $request, int $organization): JsonResponse
    {
        DirectoryAccess::scope($request->user(),$organization);
        return ApiResponse::page($request, DB::table('billing_reconciliations')->where('organization_id',$organization)
            ->orderByDesc('id')->paginate($request->integer('per_page',25)));
    }

    public function reconcile(BillingRequest $request, int $organization): JsonResponse
    {
        $record = $this->access->change($request,$organization,'manage','billing.usage.reconciled',function () use ($request,$organization): array {
            $values = $request->validated();
            $this->carrier($organization, $request->integer('carrier_id'));
            $call = CallRecord::where('organization_id',$organization)->whereKey($request->integer('call_id'))->firstOrFail();
            $prior = DB::table('billing_reconciliations')->where('organization_id',$organization)->where('carrier_id',$values['carrier_id'])
                ->where('reference',$values['reference'])->first();
            if ($prior) {
                foreach ($values as $key=>$value) {
                    abort_unless((string)$prior->$key === (string)$value, 409);
                }
                return (array) $prior;
            }
            $expectedSeconds = null;
            $amount = null;
            $rate = null;
            $state = 'incomplete_history';
            if (! $call->has_gaps && $call->started_at && $call->ended_at) {
                $expectedSeconds = $call->ended_at->getTimestamp() - $call->started_at->getTimestamp();
                abort_unless($expectedSeconds >= 0 && $expectedSeconds <= 604800, 422);
                $rate = DB::table('billing_rates')->where('organization_id',$organization)->where('carrier_id',$values['carrier_id'])
                    ->where('currency',$values['currency'])->where('effective_at','<=',$call->started_at->utc()->toIso8601String())->orderByDesc('effective_at')->first();
                $state = 'rate_missing';
                if ($rate) {
                    $amount = UsageCost::minor($expectedSeconds, (int) $rate->micros_per_minute, $values['currency']);
                    $state = $amount === (int) $values['reported_minor'] && $expectedSeconds === (int) $values['reported_seconds'] ? 'matched' : 'discrepancy';
                }
            }
            $id = DB::table('billing_reconciliations')->insertGetId([...$values, 'organization_id'=>$organization,'status'=>$state,
                'expected_minor'=>$amount,'expected_seconds'=>$expectedSeconds,'rate_id'=>$rate?->id,
                'difference_minor'=>$amount === null ? null : (int) $values['reported_minor'] - $amount]);
            return (array) DB::table('billing_reconciliations')->find($id);
        });
        return ApiResponse::success($request,$record);
    }

    public function summary(BillingRequest $request, int $organization): JsonResponse
    {
        DirectoryAccess::scope($request->user(),$organization);
        $rows = DB::table('billing_reconciliations')->where('organization_id',$organization)
            ->groupBy('currency','status')->orderBy('currency')->orderBy('status')
            ->selectRaw('currency,status,count(*)::bigint as records,sum(reported_minor)::bigint as reported_minor,sum(expected_minor)::bigint as expected_minor,sum(reported_seconds)::bigint as reported_seconds')->get();
        return ApiResponse::success($request,['currencies'=>$rows->all(),'source'=>'synthetic','rounding'=>'half_up_per_call']);
    }

    private function carrier(int $organization, int $id): CarrierAsset
    {
        return CarrierAsset::where('organization_id',$organization)->where('kind','carrier')->whereKey($id)->firstOrFail();
    }
}
