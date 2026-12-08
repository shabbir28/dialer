<?php

declare(strict_types=1);

namespace App\Modules\Agents;

use App\Modules\Foundation\Http\ApiRequest;

final class SoftphoneDialRequest extends ApiRequest
{
    public function authorize(): bool
    {
        $actor = $this->user();

        return !$actor->isAgent() && $actor->hasPermission('agents.read');
    }

    public function rules(): array
    {
        return [
            'destination' => ['required', 'string', 'regex:/^\+?[0-9]{7,20}$/D'],
            'expected_extension' => ['sometimes', 'string', 'regex:/^[0-9]{1,16}$/D'],
        ];
    }
}
