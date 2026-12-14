<?php

declare(strict_types=1);

use App\Modules\StateCallTimes\StateCallTimeController;
use Illuminate\Support\Facades\Route;

Route::controller(StateCallTimeController::class)->prefix('organizations/{organization}/state-call-times')->whereNumber('organization')->group(function (): void {
    Route::get('', 'index')->name('state-call-times.index');
    Route::post('', 'store')->name('state-call-times.store');
    Route::patch('{rule}', 'update')->whereNumber('rule')->name('state-call-times.update');
    Route::delete('{rule}', 'destroy')->whereNumber('rule')->name('state-call-times.destroy');
});
