<?php

declare(strict_types=1);

use App\Modules\ConfigurationReview\RegistryController;
use Illuminate\Support\Facades\Route;
use App\Modules\Carriers\ExtensionImportController;

Route::post('organizations/{organization}/carrier-assets/extensions/import',ExtensionImportController::class)->whereNumber('organization');

Route::get('organizations/{organization}/carrier-assets/health', \App\Modules\Carriers\TrunkHealthController::class)->whereNumber('organization')->name('carriers.health');
Route::get('organizations/{organization}/carrier-assets/extension-presence', \App\Modules\Carriers\ExtensionPresenceController::class)->whereNumber('organization')->middleware('throttle:90,1')->name('carriers.extension-presence');
Route::get('organizations/{organization}/carrier-assets/ping', \App\Modules\Carriers\TrunkPingController::class)->whereNumber('organization')->middleware('throttle:90,1')->name('carriers.ping');

Route::prefix('organizations/{organization}/carrier-assets')->whereNumber('organization')->name('carriers.')->controller(RegistryController::class)->group(function (): void {
    Route::get('', 'index')->name('index');
    Route::post('', 'store')->name('store');
    Route::prefix('{record}')->whereNumber('record')->group(function (): void {
        Route::patch('', 'update')->name('update');
        Route::delete('', 'archive')->name('archive');
        Route::delete('permanent', 'destroy')->name('destroy');
        Route::get('comparison', 'comparison')->name('comparison');
        Route::get('versions', 'versions')->name('versions');
        Route::post('versions', 'draft')->name('draft');
        Route::post('versions/{version}/approve', 'review')->whereNumber('version')->name('approve');
        Route::post('versions/{version}/publish', 'review')->whereNumber('version')->name('publish');
    });
});
