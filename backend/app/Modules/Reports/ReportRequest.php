<?php

declare(strict_types=1);

namespace App\Modules\Reports;

use App\Modules\Foundation\Http\ApiRequest;
use Illuminate\Validation\Rule;

final class ReportRequest extends ApiRequest
{
    public function authorize(): bool
    {
        if ($this->route()->getActionMethod() === 'agentTime') {
            return $this->user()?->hasPermission('reports.read') && $this->user()->hasPermission('agents.read');
        }
        return $this->user()?->hasPermission(
            'reports.' .
                (in_array($this->route()->getActionMethod(), ['daily', 'index','rehearsal','operations','vicidial','vicidialMenu'], true) ? 'read' : 'manage'),
        ) === true;
    }
    public function rules(): array
    {
        $window = [
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
            'timezone' => ['required', 'timezone'],
        ];
        return match ($this->route()->getActionMethod()) {
            'daily' => [...$window, ...self::paginationRules()],
            'agentTime' => [...$window,...self::paginationRules(),'agent_id'=>'sometimes|integer:strict|min:1','period_total'=>'sometimes|boolean:strict'],
            'operations' => [...$window, ...self::paginationRules(), ...$this->operationalFilters()],
            'rehearsal' => ['report'=>['required',Rule::in(ReportRehearsal::REPORTS)],
                'scenario'=>'required|in:service-desk,after-hours,empty',
                ...($this->input('report')==='Transfer Performance'
                    ? ['group'=>['sometimes',Rule::in(ReportRehearsal::TRANSFER_GROUPS)]] : [])],
            'vicidial' => [...$window, 'campaign_ids' => ['sometimes', 'array', 'max:50'], 'campaign_ids.*' => ['integer:strict', 'min:1'],
                'user_ids' => ['sometimes', 'array', 'max:200'], 'user_ids.*' => ['integer:strict', 'min:1'],
                'team_ids' => ['sometimes', 'array', 'max:100'], 'team_ids.*' => ['integer:strict', 'min:1']],
            'store' => $window,
            'index' => self::paginationRules() + self::windowRules(),
            default => [],
        };
    }

    private function operationalFilters(): array
    {
        $report = $this->input('report');
        $filters = is_string($report) ? (OperationalReport::FILTERS[$report] ?? []) : [];
        $options = [
            'search' => ['string', 'min:1', 'max:80'],
            'queue' => ['string', 'regex:/^[A-Za-z0-9_-]{1,48}$/D'],
            'category' => ['integer:strict', 'min:1'],
            'direction' => ['in:inbound,outbound,unknown'],
            'state' => [$report === 'callbacks' ? 'in:pending,cancelled' : 'in:active,completed,incomplete'],
            'target' => ['integer:strict', Rule::in([10, 20, 30, 60])],
            'group' => ['in:day,carrier,direction'],
            'currency' => ['string', 'regex:/^[A-Z]{3}$/D'],
        ];
        $rules = ['report' => ['required', 'string', Rule::in(array_keys(OperationalReport::PERMISSIONS))],
            'filter' => ['sometimes', 'array:'.implode(',', $filters)]];
        foreach ($filters as $key) {
            $rules['filter.'.$key] = ['sometimes', ...$options[$key]];
        }
        return $rules;
    }
}
