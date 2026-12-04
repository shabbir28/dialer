<?php

declare(strict_types=1);

namespace App\Modules\Calls;

use App\Modules\Foundation\Http\ApiRequest;

final class CallRequest extends ApiRequest
{
    public function authorize(): bool
    {
        return true;
    }
    public function rules(): array
    {
        return match ($this->route()->getName()) {
            "calls.index", "key.calls.index", "key.cdr.index" => self::paginationRules(),
            "calls.replay" => ["scenario" => "required|in:complete,partial,recovered"],
            default => [],
        };
    }
}
