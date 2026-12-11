<?php

declare(strict_types=1);

use App\Modules\Scripts\ScriptController;
use Illuminate\Support\Facades\Route;

Route::prefix('organizations/{organization}/scripts')->whereNumber('organization')->controller(ScriptController::class)->group(function (): void {
    Route::get('', 'index')->name('scripts.index');
    Route::post('', 'store')->name('scripts.store');
    Route::get('variables', 'variables')->name('scripts.variables');
    Route::post('preview', 'preview')->name('scripts.preview');
    Route::get('{code}', 'show')->name('scripts.show');
    Route::put('{code}', 'update')->name('scripts.update');
    Route::delete('{code}', 'destroy')->name('scripts.destroy');
});
