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
            'index' => self::paginationRules() + ['campaign_id' => ['nullable', 'required_with:with_groups', 'integer', 'min:1'],'search' => ['sometimes', 'nullable', 'string', 'max:20', 'regex:/^[0-9+() .-]*$/D'],
                'all' => ['sometimes', 'boolean', 'prohibits:campaign_id'], 'added_since' => ['sometimes', 'date'], 'with_groups' => ['sometimes', 'boolean']],
            'download' => ['campaign_id' => ['sometimes', 'nullable', 'integer', 'min:1']],
            'change' => ['campaign_id' => ['sometimes', 'nullable', 'integer:strict', 'min:1'], 'list' => ['sometimes', 'in:ALL_CAMPAIGNS,ALL_ACTIVE_CAMPAIGNS,ALL_DNC_CAMPAIGNS,ALL_ACTIVE_DNC_CAMPAIGNS', 'prohibits:campaign_id'], 'mode' => ['required', 'in:add,delete'], 'numbers' => ['required', 'array', 'min:1', 'max:5000'], 'numbers.*' => ['required', 'string', 'max:40']],
            default => [],
        };
    }
}
