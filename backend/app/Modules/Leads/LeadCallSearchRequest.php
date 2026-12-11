<?php

declare(strict_types=1);

namespace App\Modules\Leads;

use App\Modules\Foundation\Http\ApiRequest;

final class LeadCallSearchRequest extends ApiRequest
{
    public function authorize(): bool
    {
        return $this->user()?->hasPermission('leads.read') === true;
    }

    public function rules(): array
    {
        return ['phone_number' => ['required', 'string', 'min:4', 'max:40', 'regex:/\d{4}/']];
    }
}
