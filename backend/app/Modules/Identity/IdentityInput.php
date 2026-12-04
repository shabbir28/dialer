<?php

declare(strict_types=1);

namespace App\Modules\Identity;

use App\Modules\Foundation\Http\ApiRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class IdentityInput
{
    public static function read(Request $request, array $rules): array
    {
        $input = $request->isMethod('GET') ? $request->query() : $request->all();
        if (array_diff_key($input, $rules) || (! $request->isMethod('GET') && $request->query->count())) {
            throw ValidationException::withMessages(['fields' => ['Unexpected request fields.']]);
        }
        if (isset($input['email']) && is_string($input['email'])) {
            $input['email'] = strtolower(trim($input['email']));
        }

        return Validator::make($input, $rules)->validate();
    }

    public static function pagination(Request $request): array
    {
        $input = self::read($request, ApiRequest::paginationRules());

        return [(int) ($input['page'] ?? 1), (int) ($input['per_page'] ?? 25)];
    }
}
