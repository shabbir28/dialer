<?php

declare(strict_types=1);

use App\Modules\Inbound\DidVicidialController;
use Illuminate\Support\Facades\Route;

Route::prefix('organizations/{organization}/inbound/dids')->whereNumber('organization')->controller(DidVicidialController::class)->group(function (): void {
    Route::get('', 'index')->name('dids.index');
    Route::get('catalog', 'catalog')->name('dids.catalog');
    Route::get('{destination}', 'show')->whereNumber('destination')->name('dids.show');
    Route::put('{destination}', 'update')->whereNumber('destination')->name('dids.update');
});
