<?php

declare(strict_types=1);

use App\Modules\TimeClock\ShiftController;
use Illuminate\Support\Facades\Route;

Route::prefix('organizations/{organization}/shifts')->whereNumber('organization')->controller(ShiftController::class)->group(function (): void {
    Route::get('', 'index')->name('shifts.index');
    Route::post('', 'store')->name('shifts.store');
    Route::patch('{shift}', 'update')->whereNumber('shift')->name('shifts.update');
    Route::delete('{shift}', 'destroy')->whereNumber('shift')->name('shifts.destroy');
});
