<?php

declare(strict_types=1);

use App\Modules\AdminRecords\AdminRecordController;
use Illuminate\Support\Facades\Route;

Route::prefix('organizations/{organization}/admin/system-settings')->whereNumber('organization')->controller(AdminRecordController::class)->group(function (): void {
    Route::get('', 'system')->name('admin.system.show')->defaults('kind', 'system');
    Route::get('schema', 'schema')->name('admin.system.schema')->defaults('kind', 'system');
    Route::put('', 'saveSystem')->name('admin.system.update')->defaults('kind', 'system');
});
