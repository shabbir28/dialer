<?php

declare(strict_types=1);

namespace App\Modules\Inbound;

use App\Modules\Foundation\Http\ApiRequest;

final class FilterPhoneGroupRequest extends ApiRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;   // the domain middleware decides read or manage
    }

    public function rules(): array
    {
        $body = ['name' => ['required', 'string', 'min:1', 'max:40'], 'description' => ['sometimes', 'nullable', 'string', 'max:100'], 'user_group_id' => ['sometimes', 'nullable', 'integer:strict', 'min:1']];

        return match ($this->route()->getActionMethod()) {
            'index' => self::paginationRules(),
            'numbers' => self::paginationRules() + ['search' => ['sometimes', 'string', 'regex:/^[0-9]{1,20}$/D']],
            'store' => ['code' => ['required', 'string', 'regex:/^[A-Za-z0-9_]{1,20}$/D']] + $body,
            'update' => ['expected_revision' => ['required', 'integer:strict', 'min:1']] + $body,
            'addNumbers', 'deleteNumbers' => ['numbers' => ['required', 'array', 'min:1', 'max:1000'], 'numbers.*' => ['required', 'string', 'max:30']],
            default => [],
        };
    }
}
