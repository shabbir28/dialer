<?php

declare(strict_types=1);

use App\Modules\SystemAdmin\SystemController;
use Illuminate\Support\Facades\Route;

Route::middleware(\App\Modules\Workspace\RequireDomainPermission::class.':settings')->group(function (): void {
    Route::get("system/settings", [SystemController::class, "settings"])->name("system.settings");
    Route::patch("system/settings", [SystemController::class, "update"])->name("system.update");
    Route::get('system/platform-settings', [\App\Modules\SystemAdmin\PlatformSettingsController::class, 'show'])->name('system.platform.show');
    Route::patch('system/platform-settings', [\App\Modules\SystemAdmin\PlatformSettingsController::class, 'update'])->name('system.platform.update');
});
Route::get("system/metrics", [SystemController::class, "metrics"])->name("system.metrics");
