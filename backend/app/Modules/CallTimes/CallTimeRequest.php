<?php

declare(strict_types=1);

namespace App\Modules\CallTimes;

use App\Modules\Foundation\Http\ApiRequest;

final class CallTimeRequest extends ApiRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;   // the domain middleware decides read or manage
    }

    public function rules(): array
    {
        $hhmm = ['required', 'integer:strict', 'between:0,2400'];
        $after = ['sometimes', 'nullable', 'string', 'max:100', 'regex:/^[A-Za-z0-9_\/.|-]*$/D'];
        $body = ['name' => ['required', 'string', 'min:1', 'max:30'], 'comments' => ['sometimes', 'nullable', 'string', 'max:255'], 'user_group_id' => ['sometimes', 'nullable', 'integer:strict', 'min:1'],
            'default_start' => $hhmm, 'default_stop' => $hhmm, 'default_afterhours' => $after,
            'days' => ['sometimes', 'array:'.implode(',', CallTimeSchedule::DAYS)], 'state_rules' => ['sometimes', 'array', 'max:60'], 'holiday_rules' => ['sometimes', 'array', 'max:60'],
            'state_rules.*' => ['string', 'distinct', 'regex:/^[A-Za-z0-9_-]{1,10}$/D'], 'holiday_rules.*' => ['string', 'distinct', 'regex:/^[A-Za-z0-9_-]{1,30}$/D']];
        foreach (CallTimeSchedule::DAYS as $day) {
            $body['days.'.$day] = ['sometimes', 'array:start,stop,afterhours'];
            $body['days.'.$day.'.start'] = ['required_with:days.'.$day, 'integer:strict', 'between:0,2400'];
            $body['days.'.$day.'.stop'] = ['required_with:days.'.$day, 'integer:strict', 'between:0,2400'];
            $body['days.'.$day.'.afterhours'] = $after;
        }
        if ($this->route('kind') === 'state') {
            $body['state'] = ['required', 'string', 'regex:/^[A-Za-z]{2}$/D'];
        }

        return match ($this->route()->getActionMethod()) {
            'index' => self::paginationRules(),
            'store' => ['code' => ['required', 'string', 'regex:/^[A-Za-z0-9_-]{1,10}$/D']] + $body,
            'update' => ['expected_revision' => ['required', 'integer:strict', 'min:1']] + $body,
            default => [],
        };
    }
}
