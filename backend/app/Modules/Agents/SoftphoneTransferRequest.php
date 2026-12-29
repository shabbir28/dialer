<?php

declare(strict_types=1);

namespace App\Modules\Agents;

use App\Modules\Foundation\Http\ApiRequest;

final class SoftphoneTransferRequest extends ApiRequest
{
    public function authorize(): bool
    {
        return $this->user()->hasPermission('softphone.read') && $this->user()->tokenCan('softphone.read');
    }

    /** An extension of the workspace, an outside number (a mobile or landline), the member's transfer campaign, or one of the member's named transfer numbers: exactly one. */
    public function rules(): array
    {
        return self::target();
    }

    /** @return array<string, list<string>> */
    public static function target(): array
    {
        return [
            'extension' => ['required_without_all:number,campaign,contact', 'prohibits:number,campaign,contact', 'string', 'regex:/^[0-9]{2,8}$/D'],
            'number' => ['required_without_all:extension,campaign,contact', 'prohibits:campaign,contact', 'string', 'regex:/^\+?[0-9]{7,20}$/D'],
            // The campaign or user group the Transfer page set for the member: the call goes to its agent who has been Ready the longest.
            'campaign' => ['sometimes', 'prohibits:contact', 'accepted'],
            // A named number from the Transfer page's "Add transfer", by id: the agent never sees the number itself.
            'contact' => ['sometimes', 'integer', 'min:1'],
        ];
    }
}
