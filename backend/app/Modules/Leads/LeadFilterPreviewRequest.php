<?php

declare(strict_types=1);

namespace App\Modules\Leads;

use App\Modules\Foundation\Http\ApiRequest;
use App\Modules\Workspace\ConfigurationRequest;
use Illuminate\Support\Facades\File;

final class LeadFilterPreviewRequest extends ApiRequest
{
    public function authorize(): bool
    {
        $actor = $this->user();
        return $actor->hasPermission('settings.read') && $actor->hasPermission('leads.read') && $actor->tokenCan('leads.read');
    }

    public function rules(): array
    {
        $fields = File::json(resource_path('configuration-catalog.json'))['lead-filters']['fields'];
        $rules = array_column($fields, null, 'key')['rules'];
        return ['list_id' => ['required', 'integer:strict', 'min:1']]
            + ConfigurationRequest::valueRules($rules, 'rules', true);
    }
}
