<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Http;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

final class ProbeRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [];
    }

    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($this->query->count() > 0) {
                $validator->errors()->add('query', 'This endpoint accepts no query parameters.');
            }
        }];
    }
}
