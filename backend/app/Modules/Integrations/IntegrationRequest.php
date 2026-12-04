<?php

declare(strict_types=1);

namespace App\Modules\Integrations;

use App\Modules\Foundation\Http\ApiRequest;
use Illuminate\Validation\Rule;

final class IntegrationRequest extends ApiRequest
{
    public const LOCAL_FIELDS = ['lead_status','list_code','campaign_code'];
    public const CRM_FIELDS = ['status','list','campaign'];
    public function authorize(): bool
    {
        $read = $this->isMethod('GET') || $this->routeIs('integrations.preview');
        $ability=$read?'integrations.read':'integrations.manage';
        return $this->user()->hasPermission($ability) && $this->user()->tokenCan($ability);
    }
    public function rules(): array
    {
        $name=['required','string','max:100'];
        return match ($this->route()->getName()) {
            'integrations.client.create'=>['name'=>$name,'expires_days'=>['required','integer','between:1,30'], ...$this->permissionRules('sometimes')],
            'integrations.client.update'=>$this->permissionRules('required'),
            'integrations.subscription.create'=>['name'=>$name],
            'integrations.enqueue'=>['call_id'=>['required','integer','min:1']],
            'integrations.mapping.create'=>['name'=>$name,'direction'=>['required',Rule::in(['import','export'])],
                'fields'=>['required','array:lead_status,list_code,campaign_code','min:1','max:3'],
                'fields.*'=>['required','distinct',Rule::in(self::CRM_FIELDS)]],
            'integrations.preview'=>['record'=>['required','array:lead_status,list_code,campaign_code,status,list,campaign','min:1','max:3'],
                'record.*'=>['required','string','regex:/^[A-Za-z0-9_-]{1,40}$/D']],
            'integrations.clients','integrations.subscriptions','integrations.deliveries','integrations.mappings'=>self::paginationRules(),
            default=>[],
        };
    }

    private function permissionRules(string $presence): array
    {
        $allowed = ClientToken::operationScopes();
        return [
            'permissions' => [$presence, 'array', 'list', 'min:1', 'max:'.count($allowed)],
            'permissions.*' => ['required', 'string', 'distinct', Rule::in($allowed)],
        ];
    }
}
