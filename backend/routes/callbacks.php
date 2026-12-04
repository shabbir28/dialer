<?php

declare(strict_types=1);

use App\Modules\Callbacks\CallbackController;
use Illuminate\Support\Facades\Route;

Route::prefix('organizations/{organization}')->whereNumber('organization')->controller(CallbackController::class)->group(function (): void {
    Route::get('callbacks','callbacks');
    Route::post('callbacks','requestCallback');
    Route::post('callbacks/{callback}/cancel','cancel')->whereNumber('callback');
    Route::get('disposition-categories','categories');
    Route::post('disposition-categories','newCategory');
    Route::get('dispositions','outcomes');
    Route::post('dispositions','record');
});
