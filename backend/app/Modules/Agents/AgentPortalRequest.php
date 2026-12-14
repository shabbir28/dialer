<?php

declare(strict_types=1);

namespace App\Modules\Agents;

use App\Modules\Foundation\Http\ApiRequest;
use Illuminate\Validation\Rule;

final class AgentPortalRequest extends ApiRequest
{
    public function authorize(): bool
    {
        return $this->user()->hasPermission('agent-portal.read');
    }

    public function rules(): array
    {
        return match ($this->route()->getName()) {
            'agent-portal.presence' => ['paused' => ['required', 'boolean:strict'], 'pause_code' => ['sometimes', 'nullable', 'string', 'regex:/^[A-Za-z0-9]{1,6}$/D']],
            'agent-portal.action' => ['action' => ['required', Rule::in(['manual_dial', 'inbound_calls', 'transfer', 'hangup'])]],
            default => [],
        };
    }
}
