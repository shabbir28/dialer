<?php

declare(strict_types=1);

namespace App\Modules\Leads;

use App\Modules\Foundation\Http\ApiRequest;
use Illuminate\Validation\Rule;

final class ListVicidialRequest extends ApiRequest
{
    public function authorize(): bool
    {
        return $this->user()?->hasPermission('leads.'.($this->isMethod('GET') ? 'read' : 'manage')) === true;
    }

    public function rules(): array
    {
        if ($this->route()->getActionMethod() !== 'update') {
            return [];
        }
        $rules = ['expected_version' => ['required', 'integer:strict', 'min:0'], 'settings' => ['required', 'array:'.implode(',', array_keys(ListVicidial::catalog()))]];
        foreach (ListVicidial::catalog() as $key => $field) {
            $rules['settings.'.$key] = $field['type'] === 'choice' ? ['sometimes', 'string', Rule::in($field['options'])] : ['sometimes', 'nullable', 'string', 'max:'.$field['max']];
        }
        // Local Call Time: "campaign" (the campaign's), VICIdial's standard call times, or any call time made on Admin > Call Times.
        $organization = (int) $this->route('organization');
        $rules['settings.local_call_time'] = ['sometimes', 'string', 'max:20', Rule::in([...ListVicidial::catalog()['local_call_time']['options'],
            ...\Illuminate\Support\Facades\DB::table('call_times')->where('organization_id', $organization)->where('kind', 'call')->pluck('code')->all()])];

        return $rules;
    }
}
