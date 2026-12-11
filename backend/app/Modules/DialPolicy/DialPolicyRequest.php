<?php

declare(strict_types=1);

namespace App\Modules\DialPolicy;

use App\Modules\Foundation\Http\ApiRequest;

final class DialPolicyRequest extends ApiRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $p = fn (string $presence): string => $presence;

        return match ($this->route()->getName()) {
            'areacode-caller-ids.index', 'dial-presets.index', 'lead-recycle.index' => self::paginationRules(),
            'lead-recycle.store' => [
                'status' => ['required', \Illuminate\Validation\Rule::in(LeadRecycle::STATUSES)],
                'delay_minutes' => ['required', 'integer:strict', 'between:0,525600'],
                'max_attempts' => ['required', 'integer:strict', 'between:1,100'],
                'active' => ['sometimes', 'boolean:strict'],
            ],
            'lead-recycle.update' => [
                'status' => ['sometimes', \Illuminate\Validation\Rule::in(LeadRecycle::STATUSES)],
                'delay_minutes' => ['sometimes', 'integer:strict', 'between:0,525600'],
                'max_attempts' => ['sometimes', 'integer:strict', 'between:1,100'],
                'active' => ['sometimes', 'boolean:strict'],
            ],
            'areacode-caller-ids.store' => [
                'areacode' => ['required', 'string', 'regex:/\A[2-9][0-9]{2}\z/'],
                'caller_id' => ['required', 'string', 'max:20'],
                'active' => ['sometimes', 'boolean:strict'],
            ],
            'areacode-caller-ids.update' => [
                'areacode' => ['sometimes', 'string', 'regex:/\A[2-9][0-9]{2}\z/'],
                'caller_id' => ['sometimes', 'string', 'max:20'],
                'active' => ['sometimes', 'boolean:strict'],
            ],
            'dial-presets.store' => [
                'name' => ['required', 'string', 'max:60', 'regex:/\S/'],
                'number' => ['required', 'string', 'max:20', 'regex:/\A\+?[0-9][0-9 ().-]{5,19}\z/'],
                'active' => ['sometimes', 'boolean:strict'],
            ],
            'dial-presets.update' => [
                'name' => ['sometimes', 'string', 'max:60', 'regex:/\S/'],
                'number' => ['sometimes', 'string', 'max:20', 'regex:/\A\+?[0-9][0-9 ().-]{5,19}\z/'],
                'active' => ['sometimes', 'boolean:strict'],
            ],
            default => [],
        };
    }
}
