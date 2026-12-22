<?php

declare(strict_types=1);

namespace App\Modules\Agents;

use App\Modules\Foundation\Http\ApiRequest;
use Illuminate\Validation\Rule;

final class AgentRequest extends ApiRequest
{
    public function authorize(): bool
    {
        return true;
    }
    public function rules(): array
    {
        $name = ["required", "string", "max:100"];
        return match ($this->route()->getName()) {
            "agents.index" => self::paginationRules(),
            "agents.store" => [
                "name" => $name,
                "provider_id" => [
                    "required",
                    "string",
                    "max:120",
                    "regex:/^mock:" . (int) $this->route("organization") . ':[a-z0-9_.-]+$/D',
                ],
            ],
            "agents.update" => ["name" => ["sometimes", ...$name], "team_lead_id" => ["sometimes", "nullable", "integer:strict", "min:1"]],
            "agents.simulate" => [
                "event_id" => ["required", "string", "max:120", 'regex:/^[A-Za-z0-9_.:-]+$/D'],
                "observed_at" => ["required", "date_format:Y-m-d\TH:i:sP,Y-m-d\TH:i:s\Z"],
                "state" => ["required", Rule::in(AgentObservation::states())],
            ],
            default => [],
        };
    }
}
