<?php

declare(strict_types=1);

namespace App\Modules\Scripts;

use App\Modules\Foundation\Http\ApiRequest;

final class ScriptRequest extends ApiRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;   // the domain middleware decides read or manage
    }

    public function rules(): array
    {
        $body = ['name' => ['required', 'string', 'min:1', 'max:50'], 'comments' => ['sometimes', 'nullable', 'string', 'max:255'], 'active' => ['required', 'in:Y,N'],
            'user_group_id' => ['sometimes', 'nullable', 'integer:strict', 'min:1'], 'color' => ['sometimes', 'string', 'regex:/^#?[A-Za-z0-9]{3,19}$/D'],
            'text' => ['required', 'string', 'max:20000']];

        return match ($this->route()->getActionMethod()) {
            'index' => self::paginationRules(),
            'store' => ['code' => ['required', 'string', 'regex:/^[A-Za-z0-9_]{1,20}$/D']] + $body,
            'update' => ['expected_revision' => ['required', 'integer:strict', 'min:1']] + $body,
            'preview' => ['text' => $body['text'], 'lead_id' => ['sometimes', 'nullable', 'integer:strict', 'min:1']],
            'agent' => ['lead_id' => ['sometimes', 'integer', 'min:1'], 'number' => ['sometimes', 'string', 'regex:/^[+0-9 ()-]{7,24}$/D']],
            default => [],
        };
    }
}
