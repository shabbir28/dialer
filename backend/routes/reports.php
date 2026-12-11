<?php

declare(strict_types=1);

use App\Modules\Reports\ReportController;
use Illuminate\Support\Facades\Route;

Route::prefix('organizations/{organization}/reports')->whereNumber('organization')->controller(ReportController::class)->group(function (): void {
    Route::post('daily','daily');
    Route::post('agent-time', 'agentTime');
    Route::post('operations', 'operations');
    Route::get('vicidial', 'vicidialMenu');
    Route::post('vicidial/{report}', 'vicidial')->where('report', '[a-z-]+');
    Route::post('rehearsal', 'rehearsal');
    Route::get('exports','index');
    Route::post('exports','store');
    Route::post('exports/{record}/download','download')->whereNumber('record');
});
