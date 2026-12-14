<?php

declare(strict_types=1);

namespace App\Modules\Agents;

use App\Modules\Foundation\Http\ApiRequest;

final class RemoteAgentRequest extends ApiRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;   // the domain middleware decides read or manage
    }

    public function rules(): array
    {
        $body = ['lines' => ['required', 'integer:strict', 'between:1,999'], 'server' => ['sometimes', 'nullable', 'string', 'max:45', 'regex:/^[A-Za-z0-9_.:-]+$/D'],
            'conf_exten' => ['required', 'string', 'max:20', 'regex:/^[A-Za-z0-9_*#+-]+$/D'], 'extension_group' => ['sometimes', 'string', 'max:20', 'regex:/^[A-Za-z0-9_-]+$/D'],
            'status' => ['required', 'in:ACTIVE,INACTIVE'], 'campaign_id' => ['sometimes', 'nullable', 'integer:strict', 'min:1'],
            'on_hook_agent' => ['sometimes', 'in:Y,N'], 'on_hook_ring_time' => ['sometimes', 'integer:strict', 'between:0,999'],
            'groups' => ['sometimes', 'array', 'max:100'], 'groups.*' => ['string', 'distinct', 'regex:/^[A-Za-z0-9_]{1,20}$/D']];

        return match ($this->route()->getActionMethod()) {
            'index' => self::paginationRules(),
            'store' => ['user_start' => ['required', 'string', 'regex:/^[0-9]{1,9}$/D']] + $body,
            'update' => ['expected_revision' => ['required', 'integer:strict', 'min:1']] + $body,
            default => [],
        };
    }
}
