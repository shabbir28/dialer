<?php

declare(strict_types=1);

namespace App\Modules\ConfigurationReview;

use App\Modules\Foundation\Http\ApiRequest;
use App\Modules\Organizations\DirectoryAccess;
use Illuminate\Validation\Rule;

final class RegistryRequest extends ApiRequest
{
    public function authorize(): bool
    {
        $type = RegistryType::for($this);
        $permission = $type->value.($this->isMethod('GET') ? '.read' : '.manage');

        if (!$this->user()->hasPermission($permission) || !$this->user()->tokenCan($permission)) {
            return false;
        }
        if ($type === RegistryType::Campaign && !$this->isMethodSafe() && $this->has('options')) {
            // Resolve membership before validating references against the target organization's catalog.
            DirectoryAccess::scope($this->user(), (int) $this->route('organization'), 'manage');
        }
        return true;
    }

    public function rules(): array
    {
        $type = RegistryType::for($this);
        $name = explode('.', $this->route()->getName())[1];
        $key = ['nullable', 'string', 'max:64', 'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/D'];
        $inventoryProfile = $type === RegistryType::Carrier && !$this->routeIs('*.key');
        return match ($name) {
            'index', 'versions' => self::paginationRules(),
            'store' => ['code' => ['required', 'string', 'regex:/^[A-Z0-9][A-Z0-9_-]{0,47}$/D'],
                'name' => ['required', 'string', 'max:100'], 'kind' => ['required', Rule::in($this->routeIs('carriers.store.key') ? ['endpoint'] : $type->kinds())],
                'provider_key' => $key, ...($type === RegistryType::Campaign ? CampaignOptions::rules((int) $this->route('organization')) : []),
                // A group's campaign must be a live top-level campaign in the same organization.
                ...($type === RegistryType::Campaign ? ['parent_id' => ['sometimes', 'nullable', 'integer:strict',
                    Rule::exists('campaigns', 'id')->where('organization_id', (int) $this->route('organization'))
                        ->whereNull('parent_id')->whereNull('archived_at')]] : []),
                ...($inventoryProfile ? ['profile'=>'sometimes|required|array'] : [])],
            'update' => ['name' => ['sometimes', 'required', 'string', 'max:100'], 'provider_key' => $key,
                ...($type === RegistryType::Campaign && !$this->routeIs('*.key') ? [
                    ...CampaignOptions::rules((int) $this->route('organization')),
                    'expected_revision' => [Rule::requiredIf($this->has('options')), Rule::prohibitedIf(!$this->has('options')), 'integer:strict','min:0'],
                ] : []), ...($inventoryProfile ? [
                    'profile'=>'sometimes|required|array',
                    'expected_profile_version'=>[Rule::requiredIf($this->has('profile')),Rule::prohibitedIf(!$this->has('profile')),'integer:strict','min:0'],
                ] : [])],
            'clone' => ['code' => ['required', 'string', 'regex:/^[A-Z0-9][A-Z0-9_-]{0,47}$/D'], 'name' => ['required', 'string', 'max:100']],
            'draft' => ['desired_state' => ['required', Rule::in($type->states())],
                'rollback_plan' => ['required', 'string', 'min:8', 'max:320'],
                ...($type === RegistryType::Campaign ? CampaignOptions::rules((int) $this->route('organization')) : [])],
            default => [],
        };
    }
}
