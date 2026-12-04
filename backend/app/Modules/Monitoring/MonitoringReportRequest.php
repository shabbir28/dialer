<?php

declare(strict_types=1);

namespace App\Modules\Monitoring;

use App\Modules\Foundation\Http\ApiRequest;

final class MonitoringReportRequest extends ApiRequest
{
    public function rules(): array
    {
        return ['source' => ['sometimes', 'in:auto,workspace,service-desk,after-hours']];
    }
}
