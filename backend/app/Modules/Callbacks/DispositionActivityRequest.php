<?php

declare(strict_types=1);

namespace App\Modules\Callbacks;

use App\Modules\Foundation\Http\ApiRequest;
use App\Modules\Identity\User;

final class DispositionActivityRequest extends ApiRequest
{
    public function authorize(): bool
    {
        $user = $this->user();
        return $user && in_array($user->platform_role, [User::ROLES['super_admin'], User::ROLES['admin']], true)
            && $user->hasPermission('callbacks.read') && $user->hasPermission('calls.read')
            && $user->hasPermission('campaigns.read') && $user->hasPermission('reports.read')
            && (!$this->routeIs('disposition-activity.export') || $user->hasPermission('reports.manage'));
    }

    public function rules(): array
    {
        $rules = [
            'from' => ['required', 'date_format:Y-m-d\TH:i:s\Z'],
            'to' => ['required', 'date_format:Y-m-d\TH:i:s\Z', 'after:from'],
            'campaign' => ['sometimes', 'string', 'regex:/\A(global|[1-9][0-9]{0,17})\z/'],
        ];
        return $this->routeIs('disposition-activity.export') ? $rules : $rules + self::paginationRules();
    }
}
