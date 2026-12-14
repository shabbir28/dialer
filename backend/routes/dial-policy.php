<?php

declare(strict_types=1);

use App\Modules\DialPolicy\AreaCodeCallerIdController;
use App\Modules\DialPolicy\DialPresetController;
use Illuminate\Support\Facades\Route;

Route::prefix('organizations/{organization}')->whereNumber('organization')->group(function (): void {
    Route::controller(AreaCodeCallerIdController::class)->prefix('areacode-caller-ids')->group(function (): void {
        Route::get('', 'index')->name('areacode-caller-ids.index');
        Route::post('', 'store')->name('areacode-caller-ids.store');
        Route::patch('{rule}', 'update')->whereNumber('rule')->name('areacode-caller-ids.update');
        Route::delete('{rule}', 'destroy')->whereNumber('rule')->name('areacode-caller-ids.destroy');
    });
    Route::controller(\App\Modules\DialPolicy\LeadRecycleRuleController::class)->prefix('lead-recycle-rules')->group(function (): void {
        Route::get('', 'index')->name('lead-recycle.index');
        Route::post('', 'store')->name('lead-recycle.store');
        Route::patch('{rule}', 'update')->whereNumber('rule')->name('lead-recycle.update');
        Route::delete('{rule}', 'destroy')->whereNumber('rule')->name('lead-recycle.destroy');
    });
    Route::controller(\App\Modules\DialPolicy\HopperController::class)->group(function (): void {
        Route::get('hopper', 'show')->name('hopper.show');
        Route::put('hopper/settings', 'settings')->name('hopper.settings');
        Route::post('hopper/refill', 'refill')->name('hopper.refill');
        Route::get('list-mix', 'mix')->name('list-mix.show');
        Route::put('list-mix', 'replaceMix')->name('list-mix.replace');
    });
    Route::controller(DialPresetController::class)->prefix('dial-presets')->group(function (): void {
        Route::get('', 'index')->name('dial-presets.index');
        Route::post('', 'store')->name('dial-presets.store');
        Route::patch('{preset}', 'update')->whereNumber('preset')->name('dial-presets.update');
        Route::delete('{preset}', 'destroy')->whereNumber('preset')->name('dial-presets.destroy');
    });
});
