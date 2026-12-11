<?php

declare(strict_types=1);

namespace App\Modules\AdminRecords;

use App\Modules\Foundation\Http\ApiRequest;
use Illuminate\Validation\Rule;

final class AdminRecordRequest extends ApiRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;   // the domain middleware decides read or manage
    }

    public function rules(): array
    {
        $kind = (string) $this->route('kind');
        $method = $this->route()->getActionMethod();
        $method = $method === 'saveSystem' ? 'update' : $method;
        if ($method === 'index') {
            return self::paginationRules() + ['search' => ['sometimes', 'nullable', 'string', 'max:50']];
        }
        if (! in_array($method, ['store', 'update'], true)) {
            return [];
        }
        $fields = AdminCatalog::fields($kind);
        $rules = ['user_group_id' => ['sometimes', 'nullable', 'integer:strict', 'min:1'], 'settings' => ['present', 'array:'.implode(',', array_keys($fields))]];
        foreach ($fields as $key => $field) {
            $rules['settings.'.$key] = match (true) {
                ($field['secret'] ?? false) === true => ['sometimes', 'nullable', 'string', 'max:'.($field['max'] ?? 4000)],
                $field['type'] === 'select' => ['sometimes', 'string', Rule::in($field['options'])],
                default => ['sometimes', 'nullable', 'string', 'max:'.($field['max'] ?? 255)],
            };
        }
        if ($method === 'store' && $kind !== 'system') {
            $rules['code'] = ['required', 'string', 'regex:'.AdminCatalog::KINDS[$kind][1]];
        }
        if ($method === 'update') {
            $rules['expected_revision'] = ['required', 'integer:strict', 'min:'.($kind === 'system' ? 0 : 1)];
            $rules['clear_secrets'] = ['sometimes', 'array', 'max:20'];
            $rules['clear_secrets.*'] = ['string', Rule::in(AdminCatalog::secretKeys($kind))];
        }

        return $rules;
    }
}
