<?php

declare(strict_types=1);

namespace App\Modules\Workspace;

use App\Modules\Foundation\Http\ApiRequest;

final class ResourcePreferenceRequest extends ApiRequest
{
    public function authorize(): bool { return true; }

    public function rules(): array
    {
        return $this->isMethod('GET') ? [] : ['expected_version'=>'required|integer:strict|min:0','settings'=>'present|array']
            + ($this->routeIs('lists.preferences.*', 'inbound.preferences.save') ? ['name'=>'sometimes|required|string|max:100'] : [])
            + ($this->routeIs('inbound.preferences.save') ? ['code'=>['sometimes','string','regex:/^did_[1-9][0-9]{6,14}$/D']] : []);
    }
}
