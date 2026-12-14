<?php

declare(strict_types=1);

namespace App\Modules\Monitoring;

use App\Modules\Foundation\Http\ApiRequest;

final class MonitoringRealtimeRequest extends ApiRequest
{
    public function rules(): array
    {
        return [
            'campaign_id' => ['sometimes', 'integer:strict', 'min:1'],
            'team_id' => ['sometimes', 'integer:strict', 'min:1'],
            'hide_paused' => ['sometimes', 'boolean'],
            'mode' => ['sometimes', 'in:all,auto,manual,inbound'],
        ];
    }

    protected function prepareForValidation(): void
    {
        foreach (['campaign_id', 'team_id'] as $key) {
            if ($this->has($key) && is_string($this->input($key)) && ctype_digit($this->input($key))) {
                $this->merge([$key => (int) $this->input($key)]);
            }
        }
        if ($this->has('hide_paused')) {
            $this->merge(['hide_paused' => filter_var($this->input('hide_paused'), FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? $this->input('hide_paused')]);
        }
    }
}
