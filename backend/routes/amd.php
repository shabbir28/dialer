<?php

declare(strict_types=1);

use App\Modules\Amd\AmdController;
use Illuminate\Support\Facades\Route;

Route::prefix('organizations/{organization}/amd')->whereNumber('organization')->controller(AmdController::class)->group(function (): void {
    Route::get('', 'index')->name('amd.index');
    Route::post('checks/{step}', 'run')->whereIn('step', ['register', 'connect'])->name('amd.run');
    Route::get('campaigns', 'campaigns')->name('amd.campaigns');
    Route::get('results', 'results')->name('amd.results');
    Route::put('campaigns', 'updateAll')->name('amd.campaigns.all');
    Route::put('campaigns/{campaign}', 'update')->whereNumber('campaign')->name('amd.campaigns.update');
});
