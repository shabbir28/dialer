<?php

declare(strict_types=1);

namespace App\Modules\Campaigns;

use App\Modules\Foundation\Http\ApiRequest;

final class CampaignDidRequest extends ApiRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return match ($this->route()->getName()) {
            'campaign-dids.index' => self::paginationRules(),
            'campaign-dids.unassigned', 'campaign-dids.next-extension' => [],
            'campaign-dids.store' => [
                'did' => ['required', 'string', 'max:24', 'regex:/\A\+?[0-9 ()\-.]{7,24}\z/'],
                'name' => ['sometimes', 'nullable', 'string', 'max:80'],
                'scope' => ['required', 'in:campaign,inbound'],
                'carrier_code' => ['sometimes', 'nullable', 'string', 'regex:/\A[A-Z0-9][A-Z0-9_-]{0,47}\z/'],
                'carrier_codes' => ['sometimes', 'array', 'max:10'],
                'carrier_codes.*' => ['string', 'regex:/\A[A-Z0-9][A-Z0-9_-]{0,47}\z/'],
                'campaign_id' => ['required_if:scope,campaign', 'prohibited_if:scope,inbound', 'integer:strict', 'min:1'],
            ],
            'campaign-dids.update' => [
                'name' => ['sometimes', 'nullable', 'string', 'max:80'],
                'did' => ['sometimes', 'string', 'max:24', 'regex:/\A\+?[0-9 ()\-.]{7,24}\z/'],
                'carrier_codes' => ['sometimes', 'array', 'max:10'],
                'carrier_codes.*' => ['string', 'regex:/\A[A-Z0-9][A-Z0-9_-]{0,47}\z/'],
            ],
            default => [],
        };
    }
}
