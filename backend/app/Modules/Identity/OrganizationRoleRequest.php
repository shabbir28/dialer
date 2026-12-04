<?php

declare(strict_types=1);

namespace App\Modules\Identity;

use App\Modules\Foundation\Http\ApiRequest;
use Illuminate\Validation\Rule;

final class OrganizationRoleRequest extends ApiRequest
{
    public function authorize(): bool
    {
        return $this->user()->hasPermission($this->isMethodSafe()?'identity.users.read':'identity.users.manage');
    }

    public function rules(): array
    {
        if ($this->isMethodSafe()) return self::paginationRules();
        $version = ['expected_version'=>'required|integer:strict|min:1'];
        if ($this->isMethod('DELETE')) return $version;
        return ['name'=>'required|string|max:100','grants'=>'present|array|list|max:28',
            'grants.*'=>['string','distinct',Rule::in(OrganizationRole::grants())],
            'members'=>'present|array|list|max:250','members.*'=>'integer:strict|min:1|distinct',
            'groups'=>'present|array|list|max:250','groups.*'=>'integer:strict|min:1|distinct',
            ...($this->isMethod('PUT')?$version:[])];
    }
}
