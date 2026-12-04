<?php

declare(strict_types=1);

namespace App\Modules\RoutingPolicy;

use App\Modules\Foundation\Http\ApiRequest;

final class RoutingRequest extends ApiRequest
{
    public function authorize(): bool
    {
        return true;
    }
    public function rules(): array
    {
        $targets = [
            "primary_queue_id" => "required|integer|min:1",
            "fallback_queue_id" => "nullable|integer|min:1|different:primary_queue_id",
            "carrier_asset_id" => "nullable|integer|min:1",
        ];
        return match ($this->route()->getName()) {
            "routing.index", "routing.versions", "routing.traces" => self::paginationRules(),
            "routing.store" => ["name" => "required|string|max:100", ...$targets],
            "routing.revise" => ["expected_version" => "required|integer|min:1", ...$targets],
            "routing.simulate" => [
                "version" => "required|integer|min:1",
                "scenario" => "required|in:normal,busy,unavailable",
                "direction" => "required|in:inbound,outbound",
                "subject_ref" => [
                    "required_if:direction,outbound",
                    "prohibited_if:direction,inbound",
                    "string",
                    'regex:/^fixture:[a-z0-9_-]{1,48}$/D',
                ],
                "evaluated_at" => "required|date_format:Y-m-d\TH:i:s\Z",
            ],
            default => [],
        };
    }
}
