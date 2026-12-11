<?php

declare(strict_types=1);

namespace App\Modules\Compliance;

use App\Modules\Foundation\Http\ApiRequest;

final class DncRequest extends ApiRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;   // the domain middleware decides read or manage
    }

    public function rules(): array
    {
        return match ($this->route()->getActionMethod()) {
            'index' => self::paginationRules() + ['search' => ['sometimes', 'nullable', 'string', 'max:20', 'regex:/^[0-9+() .-]*$/D']],
            'change' => ['mode' => ['required', 'in:add,delete'], 'numbers' => ['required', 'array', 'min:1', 'max:5000'], 'numbers.*' => ['required', 'string', 'max:40']],
            default => [],
        };
    }
}
