<?php

declare(strict_types=1);

use App\Modules\Billing\BillingController;
use Illuminate\Support\Facades\Route;

Route::prefix('organizations/{organization}/billing')->whereNumber('organization')->name('billing.')->controller(BillingController::class)->group(function (): void {
    Route::get('rates','rates')->name('rates');
    Route::post('rates','addRate')->name('rate.create');
    Route::get('reconciliations','entries')->name('entries');
    Route::post('reconciliations','reconcile')->name('reconcile');
    Route::get('summary','summary')->name('summary');
});
