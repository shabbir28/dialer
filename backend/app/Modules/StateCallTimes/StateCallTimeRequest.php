<?php

declare(strict_types=1);

namespace App\Modules\StateCallTimes;

use App\Modules\Foundation\Http\ApiRequest;

final class StateCallTimeRequest extends ApiRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $time = ['regex:/\A([01][0-9]|2[0-3]):[0-5][0-9]\z/'];
        $rules = fn (string $presence): array => [
            'state' => [$presence, 'string', 'max:8', 'regex:/\A[A-Za-z0-9_-]+\z/'],
            'name' => [$presence, 'string', 'max:100', 'regex:/\S/'],
            'zone' => [$presence, 'string', 'timezone:all'],
            'opens' => [$presence, 'string', ...$time],
            'closes' => [$presence, 'string', ...$time],
            'days' => [$presence, 'array', 'min:1', 'max:7'],
            'days.*' => ['integer:strict', 'between:1,7', 'distinct'],
            'active' => ['sometimes', 'boolean:strict'],
        ];

        return match ($this->route()->getName()) {
            'state-call-times.index' => self::paginationRules(),
            'state-call-times.store' => $rules('required'),
            'state-call-times.update' => $rules('sometimes'),
            default => [],
        };
    }

    public function after(): array
    {
        return [function ($validator): void {
            $input = $validator->getData();
            if (isset($input['opens'], $input['closes']) && is_string($input['opens']) && is_string($input['closes']) && $input['opens'] >= $input['closes']) {
                $validator->errors()->add('closes', 'Closing time must be after opening time.');
            }
        }];
    }
}
