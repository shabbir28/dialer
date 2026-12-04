<?php

declare(strict_types=1);

use App\Modules\Monitoring\MonitoringController;
use Illuminate\Support\Facades\Route;

Route::prefix('organizations/{organization}/monitoring')->whereNumber('organization')->group(function (): void {
    Route::get('snapshot', [MonitoringController::class, 'snapshot'])->name('monitoring.snapshot');
    Route::get('report', [MonitoringController::class, 'report'])->name('monitoring.report');
    Route::post('subscriptions', [MonitoringController::class, 'subscribe'])->name('monitoring.subscribe');
});
