<?php

declare(strict_types=1);

use App\Modules\Inbound\FilterPhoneGroupController;
use Illuminate\Support\Facades\Route;

Route::prefix('organizations/{organization}/inbound/filter-phone-groups')->whereNumber('organization')->controller(FilterPhoneGroupController::class)->group(function (): void {
    Route::get('', 'index')->name('filter-phone-groups.index');
    Route::post('', 'store')->name('filter-phone-groups.store');
    Route::get('{code}', 'show')->name('filter-phone-groups.show');
    Route::put('{code}', 'update')->name('filter-phone-groups.update');
    Route::delete('{code}', 'destroy')->name('filter-phone-groups.destroy');
    Route::get('{code}/numbers', 'numbers')->name('filter-phone-groups.numbers');
    Route::post('{code}/numbers', 'addNumbers')->name('filter-phone-groups.numbers.add');
    Route::post('{code}/numbers/delete', 'deleteNumbers')->name('filter-phone-groups.numbers.delete');
});
