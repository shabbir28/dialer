<?php

declare(strict_types=1);

use App\Modules\CallTimes\CallTimeController;
use App\Modules\CallTimes\HolidayController;
use Illuminate\Support\Facades\Route;

foreach (['call-times' => 'call', 'state-call-times' => 'state'] as $path => $kind) {
    Route::prefix('organizations/{organization}/'.$path)->whereNumber('organization')->controller(CallTimeController::class)->group(function () use ($path, $kind): void {
        Route::get('', 'index')->name($path.'.index')->defaults('kind', $kind);
        Route::post('', 'store')->name($path.'.store')->defaults('kind', $kind);
        if ($kind === 'call') {
            Route::post('defaults', 'defaults')->name('call-times.defaults')->defaults('kind', $kind);
        }
        Route::get('{code}', 'show')->name($path.'.show')->defaults('kind', $kind);
        Route::put('{code}', 'update')->name($path.'.update')->defaults('kind', $kind);
        Route::delete('{code}', 'destroy')->name($path.'.destroy')->defaults('kind', $kind);
    });
}
Route::prefix('organizations/{organization}/call-time-holidays')->whereNumber('organization')->controller(HolidayController::class)->group(function (): void {
    Route::get('', 'index')->name('holidays.index');
    Route::post('', 'store')->name('holidays.store');
    Route::get('{code}', 'show')->name('holidays.show');
    Route::put('{code}', 'update')->name('holidays.update');
    Route::delete('{code}', 'destroy')->name('holidays.destroy');
});
