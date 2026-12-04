<?php

declare(strict_types=1);

namespace App\Modules\Carriers;

use App\Modules\Foundation\Http\ApiRequest;

final class TrunkPreviewRequest extends ApiRequest
{
    public function authorize(): bool
    {
        return $this->user()->hasPermission('carriers.read') && $this->user()->tokenCan('carriers.read');
    }

    public function rules(): array
    {
        return ['digits' => ['required', 'string', 'regex:/^[0-9*#]{1,32}$/D'], ...TrunkRoutingRules::factRules()];
    }
}
