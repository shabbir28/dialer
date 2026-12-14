<?php

declare(strict_types=1);

namespace App\Modules\Organizations;

use App\Modules\Foundation\Http\ApiRequest;
use App\Modules\Reports\VicidialReports;
use Illuminate\Validation\Rule;

final class GroupVicidialRequest extends ApiRequest
{
    public function authorize(): bool
    {
        return $this->user()?->hasPermission('organizations.'.($this->isMethod('GET') ? 'read' : 'manage')) === true;
    }

    public function rules(): array
    {
        if ($this->isMethod('GET')) {
            return [];
        }
        $rules = ['expected_version' => ['required', 'integer:strict', 'min:0'],
            'settings' => ['sometimes', 'array:'.implode(',', array_keys(GroupVicidial::catalog()))],
            'lists' => ['sometimes', 'array:'.implode(',', GroupVicidial::LISTS)]];
        foreach (GroupVicidial::catalog() as $key => $field) {
            $rules['settings.'.$key] = $field['type'] === 'choice' ? ['sometimes', 'string', Rule::in($field['options'])] : ['sometimes', 'nullable', 'string', 'max:'.$field['max']];
        }
        foreach (GroupVicidial::LISTS as $key) {
            $rules['lists.'.$key] = ['sometimes', 'array', 'max:200'];
            $rules['lists.'.$key.'.*'] = $key === 'allowed_reports' ? ['string', 'distinct', Rule::in(array_keys(VicidialReports::REPORTS))] : ($key === 'shifts' ? ['string', 'distinct', 'regex:/^[A-Za-z0-9_-]{1,20}$/D'] : ['integer:strict', 'distinct', 'min:1']);
        }

        return $rules;
    }
}
