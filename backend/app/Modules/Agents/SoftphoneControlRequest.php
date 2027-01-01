<?php

declare(strict_types=1);

namespace App\Modules\Agents;

use App\Modules\Foundation\Http\ApiRequest;

final class SoftphoneControlRequest extends ApiRequest
{
    public function authorize(): bool
    {
        return $this->user()->hasPermission('softphone.read') && $this->user()->tokenCan('softphone.read');
    }

    public function rules(): array
    {
        return match ($this->route()->getName()) {
            // A consult (3-way) goes to an extension, an outside number, the transfer campaign, a named number or an in-group: exactly one.
            'softphone.warm.start' => [
                'extension' => ['required_without_all:number,campaign,contact,queue', 'prohibits:number,campaign,contact,queue', 'string', 'regex:/^[0-9]{2,8}$/D'],
                'number' => ['required_without_all:extension,campaign,contact,queue', 'prohibits:campaign,contact,queue', 'string', 'regex:/^\+?[0-9]{7,20}$/D'],
                'campaign' => ['sometimes', 'prohibits:contact,queue', 'accepted'],
                'contact' => ['sometimes', 'prohibits:queue', 'integer', 'min:1'],
                // An in-group the campaign allows (Allowed Transfer Groups): its first free agent joins the consult room.
                'queue' => ['sometimes', 'string', 'regex:/^org[0-9]{1,9}i[1-9][0-9]{0,9}$/D'],
            ],
            'softphone.queue-transfer' => ['queue' => ['required', 'string', 'regex:/^org[0-9]{1,9}(?:support|i[1-9][0-9]{0,9})$/D']],
            'softphone.recording' => ['action' => ['required', 'string', 'in:pause,resume']],
            default => [],
        };
    }
}
