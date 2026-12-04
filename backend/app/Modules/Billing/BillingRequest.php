<?php

declare(strict_types=1);

namespace App\Modules\Billing;

use App\Modules\Foundation\Http\ApiRequest;
use Illuminate\Validation\Rule;

final class BillingRequest extends ApiRequest
{
    public function authorize(): bool
    {
        $ability = $this->isMethod('GET') ? 'billing.read' : 'billing.manage';
        return $this->user()->hasPermission($ability) && $this->user()->tokenCan($ability);
    }

    public function rules(): array
    {
        $id = ['required','integer','min:1'];
        $currency = ['required',Rule::in(['USD','EUR','GBP','JPY'])];
        return match ($this->route()->getName()) {
            'billing.rate.create' => ['carrier_id'=>$id,'currency'=>$currency,'micros_per_minute'=>['required','integer','between:0,100000000'],
                'effective_at'=>['required','date_format:Y-m-d\TH:i:s\Z']],
            'billing.reconcile' => ['carrier_id'=>$id,'call_id'=>$id,'currency'=>$currency,'reference'=>['required','regex:/^[A-Za-z0-9_-]{1,64}$/D'],
                'reported_seconds'=>['required','integer','between:0,604800'],'reported_minor'=>['required','integer','between:0,999999999999']],
            'billing.summary' => [],
            default => self::paginationRules(),
        };
    }
}
