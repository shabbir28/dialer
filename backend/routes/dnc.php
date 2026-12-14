<?php

declare(strict_types=1);

use App\Modules\Compliance\DncController;
use Illuminate\Support\Facades\Route;

Route::prefix('organizations/{organization}/dnc-numbers')->whereNumber('organization')->controller(DncController::class)->group(function (): void {
    Route::get('', 'index')->name('dnc.index');
    Route::get('download', 'download')->name('dnc.download');
    Route::post('', 'change')->name('dnc.change');
});
