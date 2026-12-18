<?php

declare(strict_types=1);

use App\Modules\Dialing\DialerSettingsController;
use Illuminate\Support\Facades\Route;

Route::prefix('organizations/{organization}/dialer-settings')->whereNumber('organization')->controller(DialerSettingsController::class)->group(function (): void {
    Route::get('', 'index')->name('dialer-settings.index');
    Route::get('hopper', 'hopper')->name('dialer-settings.hopper');
    Route::put('{campaign}', 'update')->whereNumber('campaign')->name('dialer-settings.update');
});
