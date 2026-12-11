<?php

declare(strict_types=1);

use App\Modules\Inbound\InboundGroupController;
use Illuminate\Support\Facades\Route;

Route::prefix('organizations/{organization}/inbound-groups')->whereNumber('organization')->controller(InboundGroupController::class)->group(function (): void {
    Route::get('', 'index')->name('inbound-groups.index');
    Route::post('', 'store')->name('inbound-groups.store');
    Route::get('catalog', 'catalog')->name('inbound-groups.catalog');
    Route::get('{code}', 'show')->name('inbound-groups.show');
    Route::put('{code}', 'update')->name('inbound-groups.update');
    Route::delete('{code}', 'destroy')->name('inbound-groups.destroy');
});
