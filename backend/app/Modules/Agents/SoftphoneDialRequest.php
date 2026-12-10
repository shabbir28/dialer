<?php

declare(strict_types=1);

namespace App\Modules\Agents;

use App\Modules\Foundation\Http\ApiRequest;

final class SoftphoneDialRequest extends ApiRequest
{
    public function authorize(): bool
    {
        $actor = $this->user();

        // Dispatchers, and softphone-only custom-role members dialing from their own extension. The contact check still applies.
        return !$actor->isAgent() && ($actor->hasPermission('agents.read')
            || ($actor->isCustomRole() && $actor->hasPermission('softphone.read') && $actor->tokenCan('softphone.read')));
    }

    public function rules(): array
    {
        return [
            'destination' => ['required', 'string', 'regex:/^\+?[0-9]{7,20}$/D'],
            'expected_extension' => ['sometimes', 'string', 'regex:/^[0-9]{1,16}$/D'],
        ];
    }
}
