<?php

declare(strict_types=1);

use App\Modules\Voice\VoiceBotController;
use Illuminate\Support\Facades\Route;

Route::prefix('organizations/{organization}/bots')->whereNumber('organization')->controller(VoiceBotController::class)->group(function (): void {
    Route::get('', 'index')->name('bots.index');
    Route::post('', 'store')->name('bots.store');
    Route::put('{bot}', 'update')->whereNumber('bot')->name('bots.update');
    Route::delete('{bot}', 'destroy')->whereNumber('bot')->name('bots.destroy');
});
