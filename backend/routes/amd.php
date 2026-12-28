<?php

declare(strict_types=1);

use App\Modules\Amd\AmdController;
use Illuminate\Support\Facades\Route;

Route::prefix('organizations/{organization}/amd')->whereNumber('organization')->controller(AmdController::class)->group(function (): void {
    Route::get('', 'index')->name('amd.index');
    Route::post('checks/{step}', 'run')->whereIn('step', ['register', 'connect'])->name('amd.run');
    Route::put('dialplan', 'dialplan')->name('amd.dialplan');
});
