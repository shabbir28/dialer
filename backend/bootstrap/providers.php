<?php

declare(strict_types=1);

return [
    App\Providers\FoundationServiceProvider::class,
    App\Modules\Identity\IdentityServiceProvider::class,
    App\Modules\Monitoring\MonitoringServiceProvider::class,
    App\Modules\SystemAdmin\SystemServiceProvider::class,
];
