<?php

declare(strict_types=1);

use App\Modules\Inbound\CallMenuController;
use Illuminate\Support\Facades\Route;

Route::prefix('organizations/{organization}/inbound/call-menus')->whereNumber('organization')->controller(CallMenuController::class)->group(function (): void {
    Route::get('', 'index')->name('call-menus.index');
    Route::post('', 'store')->name('call-menus.store');
    Route::get('catalog', 'catalog')->name('call-menus.catalog');
    Route::get('{code}', 'show')->name('call-menus.show');
    Route::put('{code}', 'update')->name('call-menus.update');
    Route::delete('{code}', 'destroy')->name('call-menus.destroy');
});
