<?php

declare(strict_types=1);

namespace App\Modules\SystemAdmin;

use Illuminate\Queue\Events\Looping;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

final class SystemServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(WorkerHeartbeat::class);
        $this->app->scoped(PlatformSettings::class);
    }
    public function boot(): void
    {
        Event::listen(
            Looping::class,
            fn(Looping $event) => $this->app->make(WorkerHeartbeat::class)->observe($event),
        );
    }
}
