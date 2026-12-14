<?php

declare(strict_types=1);

namespace App\Modules\Inbound;

use App\Modules\Foundation\Http\ApiRequest;
use Illuminate\Validation\Rule;

final class CallMenuRequest extends ApiRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;   // the domain middleware decides read or manage
    }

    public function rules(): array
    {
        $body = ['name' => ['required', 'string', 'min:1', 'max:100'], 'user_group_id' => ['sometimes', 'nullable', 'integer:strict', 'min:1'],
            'settings' => ['sometimes', 'array:'.implode(',', array_keys(CallMenu::SETTINGS))],
            'options' => ['sometimes', 'array', 'max:25'], 'options.*' => ['array:value,description,route,route_value,context'],
            'options.*.value' => ['required', 'string', Rule::in(CallMenu::KEYS), 'distinct'],
            'options.*.description' => ['sometimes', 'nullable', 'string', 'max:255'],
            'options.*.route' => ['required', 'string', Rule::in(CallMenu::ROUTES)],
            'options.*.route_value' => ['sometimes', 'nullable', 'string', 'max:255', 'regex:/^[A-Za-z0-9_.,@+\/ -]*$/D'],
            'options.*.context' => ['sometimes', 'nullable', 'string', 'max:255', 'regex:/^[A-Za-z0-9_.,@+\/ -]*$/D']];
        foreach (CallMenu::SETTINGS as $key => [, $type, , $limit]) {
            $body['settings.'.$key] = $type === 'select' ? ['sometimes', 'string', Rule::in($limit)] : ['sometimes', 'nullable', 'string', 'max:'.$limit];
        }
        $body['settings.menu_timeout'] = ['sometimes', 'string', 'regex:/^[0-9]{1,3}$/D'];

        return match ($this->route()->getActionMethod()) {
            'index' => self::paginationRules(),
            'store' => ['code' => ['required', 'string', 'regex:/^[A-Za-z0-9_-]{1,50}$/D']] + $body,
            'update' => ['expected_revision' => ['required', 'integer:strict', 'min:1']] + $body,
            default => [],
        };
    }
}
