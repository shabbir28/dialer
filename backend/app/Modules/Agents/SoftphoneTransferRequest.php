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

    /** Either an extension of the workspace or an outside number (a mobile or landline), never both. */
    public function rules(): array
    {
        return self::target();
    }

    /** @return array<string, list<string>> */
    public static function target(): array
    {
        return [
            'extension' => ['required_without:number', 'prohibits:number', 'string', 'regex:/^[0-9]{2,8}$/D'],
            'number' => ['required_without:extension', 'string', 'regex:/^\+?[0-9]{7,20}$/D'],
        ];
    }
}
