<?php

declare(strict_types=1);

namespace App\Modules\CallTimes;

use App\Modules\Foundation\Http\ApiRequest;

final class HolidayRequest extends ApiRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;   // the domain middleware decides read or manage
    }

    public function rules(): array
    {
        $body = ['name' => ['required', 'string', 'min:1', 'max:100'], 'comments' => ['sometimes', 'nullable', 'string', 'max:255'], 'user_group_id' => ['sometimes', 'nullable', 'integer:strict', 'min:1'],
            'holiday_date' => ['required', 'date_format:Y-m-d'], 'status' => ['required', 'in:ACTIVE,INACTIVE,EXPIRED'],
            'start_time' => ['required', 'integer:strict', 'between:0,2400'], 'stop_time' => ['required', 'integer:strict', 'between:0,2400', 'gte:start_time'],
            'afterhours' => ['sometimes', 'nullable', 'string', 'max:100', 'regex:/^[A-Za-z0-9_\/.|-]*$/D']];

        return match ($this->route()->getActionMethod()) {
            'index' => self::paginationRules(),
            'store' => ['code' => ['required', 'string', 'regex:/^[A-Za-z0-9_-]{1,30}$/D']] + $body,
            'update' => ['expected_revision' => ['required', 'integer:strict', 'min:1']] + $body,
            default => [],
        };
    }
}
