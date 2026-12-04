<?php

declare(strict_types=1);

namespace App\Modules\SystemAdmin;

use App\Modules\Foundation\Http\ApiRequest;

final class SystemRequest extends ApiRequest
{
    public function authorize(): bool
    {
        return true;
    }
    public function rules(): array
    {
        return $this->isMethod("PATCH")
            ? [
                "expected_revision" => "required|integer|min:1",
                "failed_jobs_threshold" => "required|integer|between:1,10000",
                "heartbeat_window_seconds" => "required|integer|between:10,3600",
            ]
            : [];
    }
}
