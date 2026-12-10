<?php

declare(strict_types=1);

namespace App\Modules\Agents;

use App\Modules\Foundation\Http\ApiRequest;

final class SoftphoneRequest extends ApiRequest
{
    public function authorize(): bool
    {
        $actor = $this->user();
        $organization = (int) $this->route('organization');

        return $actor->hasPermission('softphone.read') && $actor->tokenCan('softphone.read')
            && (! $this->routeIs('softphone.choices') || $actor->isSuperAdmin())
            && (! $this->routeIs('softphone.select') || $actor->isSuperAdmin() ||
                ($actor->hasPermission('carriers.manage', $organization) && $actor->tokenCan('carriers.manage')));
    }

    public function rules(): array
    {
        return match ($this->route()->getName()) {
            'softphone.choices', 'softphone.dispositions' => self::paginationRules(),
            'softphone.pause-codes', 'softphone.campaign-settings', 'softphone.agent-stats' => [],
            'softphone.auto-next' => [
                'extension_id' => ['required', 'integer', 'min:1'],
                'after_id' => ['sometimes', 'integer', 'min:0'],
            ],
            'softphone.select' => [
                'extension_id' => ['required', 'integer:strict', 'min:1'],
                'previous_id' => ['present', 'nullable', 'integer:strict', 'min:1'],
            ],
            'softphone.caller-id' => ['number' => ['required', 'string', 'regex:/^\+?[0-9 ]{7,16}$/D']],
            'softphone.presence' => ['paused' => ['required', 'boolean:strict'], 'pause_code' => ['sometimes', 'nullable', 'string', 'regex:/^[A-Za-z0-9]{1,6}$/D']],
            'softphone.call-state' => ['phase' => ['required', 'string', 'in:idle,dialing,ringing,connected,wrapup']],
            default => [],
        };
    }
}
