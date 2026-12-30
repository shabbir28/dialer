<?php

declare(strict_types=1);

namespace App\Modules\Leads;

use App\Modules\Foundation\Http\ApiRequest;

final class LeadFilterRequest extends ApiRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;   // the domain middleware decides read or manage
    }

    public function rules(): array
    {
        $body = ['name' => ['required', 'string', 'min:1', 'max:30'], 'comments' => ['sometimes', 'nullable', 'string', 'max:255'],
            'user_group_id' => ['sometimes', 'nullable', 'integer:strict', 'min:1'],
            // VICIdial's Filter SQL, or (filters made before it) a list of conditions.
            'sql' => ['sometimes', 'nullable', 'string', 'max:'.VicidialFilterSql::MAX_LENGTH],
            'rules' => ['required_without:sql', 'array', 'max:12'], 'rules.*' => ['array:field,operator,values'],
            'rules.*.field' => ['required', 'string', 'regex:/^[a-zA-Z0-9_-]{1,64}$/D'],
            'rules.*.operator' => ['required', 'string', 'in:'.implode(',', LeadFilterMatcher::OPERATORS)],
            'rules.*.values' => ['required', 'array', 'min:1', 'max:200'], 'rules.*.values.*' => ['required', 'string', 'max:100']];

        return match ($this->route()->getActionMethod()) {
            'index' => self::paginationRules(),
            'store' => ['code' => ['required', 'string', 'regex:/^[A-Za-z0-9_-]{1,20}$/D']] + $body,
            'update' => ['expected_revision' => ['required', 'integer:strict', 'min:1']] + $body,
            'preview' => ['list_id' => ['required', 'integer:strict', 'min:1']],
            default => [],
        };
    }
}
