<?php

declare(strict_types=1);

use App\Modules\Dialing\DialingController;
use Illuminate\Support\Facades\Route;

Route::prefix("organizations/{organization}/dialing")
    ->whereNumber("organization")
    ->group(function (): void {
        Route::get("capabilities", [DialingController::class, "capabilities"])->name("dialing.capabilities");
        Route::get("simulations", [DialingController::class, "history"])->name("dialing.history");
        Route::get("attempts", [DialingController::class, "attempts"])->name("dialing.attempts");
        Route::post("simulations", [DialingController::class, "simulate"])->name("dialing.simulate");
    });
