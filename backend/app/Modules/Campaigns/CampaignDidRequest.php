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
            'campaign-dids.store' => [
                'did' => ['required', 'string', 'max:24', 'regex:/\A\+?[0-9 ()\-.]{7,24}\z/'],
                'scope' => ['required', 'in:campaign,inbound'],
                'campaign_id' => ['required_if:scope,campaign', 'prohibited_if:scope,inbound', 'integer:strict', 'min:1'],
            ],
            default => [],
        };
    }
}
