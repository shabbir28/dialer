<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Http;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

abstract class ApiRequest extends FormRequest
{
    public static function paginationRules(): array
    {
        return [
            'page' => ['sometimes', 'integer', 'between:1,1000000'],
            'per_page' => ['sometimes', 'integer', 'between:1,100'],
        ];
    }

    /** An optional half-open time window; send both ends or neither. */
    public static function windowRules(): array
    {
        $instant = 'date_format:Y-m-d\TH:i:s\Z';

        return [
            'from' => ['required_with:to', $instant],
            'to' => ['required_with:from', $instant, 'after:from'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if (! $this->isMethodSafe() && $this->query->count() > 0) {
                $validator->errors()->add('query', 'Send input for this operation in the request body.');
            }
            $allowed = array_map(static fn (string $path): string => explode('.', $path, 2)[0], array_keys($this->rules()));
            if (array_diff(array_keys($this->all()), $allowed) !== []) {
                $validator->errors()->add('input', 'The request contains an unexpected field.');
            }
        });
    }
}
