<?php

declare(strict_types=1);

namespace App\Modules\Agents;

use App\Modules\Foundation\Http\ApiRequest;

final class SoftphoneLiveRequest extends ApiRequest
{
    public function authorize(): bool
    {
        return $this->user()->hasPermission('softphone.read') && $this->user()->tokenCan('softphone.read');
    }

    public function rules(): array
    {
        return ['since' => ['nullable', 'date']];
    }
}
