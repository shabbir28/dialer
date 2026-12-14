<?php

declare(strict_types=1);

namespace App\Modules\Inbound;

use App\Modules\Foundation\Http\ApiRequest;
use Illuminate\Validation\Rule;

final class DidVicidialRequest extends ApiRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;   // the domain middleware decides read or manage
    }

    public function rules(): array
    {
        return match ($this->route()->getActionMethod()) {
            'index' => self::paginationRules(),
            'update' => $this->body(),
            default => [],
        };
    }

    private function body(): array
    {
        $rules = ['expected_version' => ['required', 'integer:strict', 'min:0'], 'user_group_id' => ['sometimes', 'nullable', 'integer:strict', 'min:1'],
            'settings' => ['sometimes', 'array:'.implode(',', array_keys(DidVicidial::catalog()))]];
        foreach (DidVicidial::catalog() as $key => $field) {
            $rules['settings.'.$key] = ($field['type'] ?? '') === 'select' ? ['sometimes', 'string', Rule::in($field['options'])] : ['sometimes', 'nullable', 'string', 'max:'.($field['max'] ?? 255)];
        }

        return $rules;
    }
}
