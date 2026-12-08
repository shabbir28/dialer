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

    public function rules(): array
    {
        return ['extension' => ['required', 'string', 'regex:/^[0-9]{2,8}$/D']];
    }
}
