<?php

declare(strict_types=1);

namespace App\Modules\Workspace;

use App\Modules\Foundation\Http\ApiRequest;

final class DashboardKpisRequest extends ApiRequest
{
    public function rules(): array
    {
        return [
            'campaign_id' => ['sometimes', 'integer:strict', 'min:1'],
            'range' => ['sometimes', 'in:'.implode(',', DashboardKpis::RANGES)],
            'from' => ['required_if:range,custom', 'date_format:Y-m-d'],
            'to' => ['required_if:range,custom', 'date_format:Y-m-d', 'after_or_equal:from'],
        ];
    }

    protected function prepareForValidation(): void
    {
        if ($this->has('campaign_id') && is_string($this->input('campaign_id')) && ctype_digit($this->input('campaign_id'))) {
            $this->merge(['campaign_id' => (int) $this->input('campaign_id')]);
        }
    }
}
