<?php

declare(strict_types=1);

use App\Modules\Monitoring\MonitorListenController;
use App\Modules\Monitoring\MonitorLogoutController;
use App\Modules\Monitoring\MonitoringController;
use Illuminate\Support\Facades\Route;

Route::prefix('organizations/{organization}/monitoring')->whereNumber('organization')->group(function (): void {
    Route::get('snapshot', [MonitoringController::class, 'snapshot'])->name('monitoring.snapshot');
    Route::get('realtime', [MonitoringController::class, 'realtime'])->name('monitoring.realtime');
    Route::get('campaign-summary', [MonitoringController::class, 'campaignSummary'])->name('monitoring.campaign-summary');
    Route::get('report', [MonitoringController::class, 'report'])->name('monitoring.report');
    Route::post('listen', MonitorListenController::class)->name('monitoring.listen');
    Route::post('agents/{user}/logout', MonitorLogoutController::class)->whereNumber('user')->name('monitoring.agent-logout');
    Route::post('subscriptions', [MonitoringController::class, 'subscribe'])->name('monitoring.subscribe');
});
