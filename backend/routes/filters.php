<?php

declare(strict_types=1);

use App\Modules\Leads\LeadFilterController;
use Illuminate\Support\Facades\Route;

Route::prefix('organizations/{organization}/filters')->whereNumber('organization')->controller(LeadFilterController::class)->group(function (): void {
    Route::get('', 'index')->name('filters.index');
    Route::post('', 'store')->name('filters.store');
    Route::get('{code}', 'show')->name('filters.show');
    Route::put('{code}', 'update')->name('filters.update');
    Route::delete('{code}', 'destroy')->name('filters.destroy');
    Route::post('{code}/preview', 'preview')->name('filters.preview');
});
