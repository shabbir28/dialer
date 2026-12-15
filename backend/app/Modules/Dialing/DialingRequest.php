<?php

declare(strict_types=1);

namespace App\Modules\Dialing;

use App\Modules\Foundation\Http\ApiRequest;

final class DialingRequest extends ApiRequest
{
    public function authorize(): bool
    {
        return true;
    }
    public function rules(): array
    {
        return match ($this->route()->getName()) {
            "dialing.history", "dialing.attempts" => self::paginationRules(),
            "dialing.simulate" => [
                "campaign_id" => "required|integer|min:1",
                "mode" => "required|in:eligibility_dry_run,history_replay",
                "subject_ref" => [
                    "required_if:mode,eligibility_dry_run",
                    "prohibited_if:mode,history_replay",
                    "string",
                    'regex:/^fixture:[a-z0-9_-]{1,48}$/D',
                ],
                "call_id" =>
                    "required_if:mode,history_replay|prohibited_if:mode,eligibility_dry_run|integer|min:1",
                "evaluated_at" => "required|date_format:Y-m-d\TH:i:s\Z",
            ],
            default => [],
        };
    }
}
