<?php

declare(strict_types=1);

namespace App\Modules\Monitoring;

use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

final class MonitoringServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Event::listen(['agents.observations.changed', 'calls.observations.changed'],
            fn (int $organization) => $this->app->make(MonitoringStream::class)->changed($organization));
    }
}
