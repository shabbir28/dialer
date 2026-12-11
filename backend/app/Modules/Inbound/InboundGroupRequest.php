<?php

declare(strict_types=1);

namespace App\Modules\Inbound;

use App\Modules\Foundation\Http\ApiRequest;
use Illuminate\Validation\Rule;

final class InboundGroupRequest extends ApiRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;   // the domain middleware decides read or manage
    }

    public function rules(): array
    {
        $body = ['name' => ['required', 'string', 'min:1', 'max:30'], 'active' => ['required', 'in:Y,N'],
            'user_group_id' => ['sometimes', 'nullable', 'integer:strict', 'min:1'],
            'settings' => ['sometimes', 'array:'.implode(',', array_keys(InboundGroupSettings::catalog()))],
            'agents' => ['sometimes', 'array', 'max:500'], 'agents.*' => ['array:user_id,rank,grade'],
            'agents.*.user_id' => ['required', 'integer:strict', 'min:1', 'distinct'],
            'agents.*.rank' => ['required', 'integer:strict', 'between:-9,9'],
            'agents.*.grade' => ['required', 'integer:strict', 'between:1,100']];
        foreach (InboundGroupSettings::catalog() as $key => $field) {
            $body['settings.'.$key] = ($field['type'] ?? '') === 'select'
                ? ['sometimes', 'string', Rule::in($field['options'])]
                : ['sometimes', 'nullable', 'string', 'max:'.($field['max'] ?? 255)];
        }

        return match ($this->route()->getActionMethod()) {
            'index' => self::paginationRules(),
            'store' => ['code' => ['required', 'string', 'regex:/^[A-Za-z0-9_]{1,20}$/D']] + $body,
            'update' => ['expected_revision' => ['required', 'integer:strict', 'min:1']] + $body,
            default => [],
        };
    }
}
