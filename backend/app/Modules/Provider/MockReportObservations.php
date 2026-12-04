<?php

declare(strict_types=1);

namespace App\Modules\Provider;

use Illuminate\Support\Facades\File;

final class MockReportObservations
{
    public function scenario(string $name): array
    {
        abort_unless(app()->environment('local', 'testing') && config('dialer.provider') === 'mock', 403);
        return $name === 'empty' ? [] : File::json(resource_path('report-replay-fixtures.json'))[$name];
    }
}
