<?php

declare(strict_types=1);

use App\Modules\AdminRecords\AdminRecordController;
use Illuminate\Support\Facades\Route;

/** The Lead Loader's saved templates (file layout and options), kept as Admin records and managed by whoever manages leads. */
Route::prefix('organizations/{organization}/loader-templates')->whereNumber('organization')->controller(AdminRecordController::class)->group(function (): void {
    Route::get('', 'index')->name('loader-templates.index')->defaults('kind', 'loader_template');
    Route::post('', 'store')->name('loader-templates.store')->defaults('kind', 'loader_template');
    Route::get('schema', 'schema')->name('loader-templates.schema')->defaults('kind', 'loader_template');
    Route::get('{code}', 'show')->name('loader-templates.show')->defaults('kind', 'loader_template');
    Route::put('{code}', 'update')->name('loader-templates.update')->defaults('kind', 'loader_template');
    Route::delete('{code}', 'destroy')->name('loader-templates.destroy')->defaults('kind', 'loader_template');
});
