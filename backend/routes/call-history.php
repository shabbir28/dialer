<?php

declare(strict_types=1);

use App\Modules\Calls\CallController;
use Illuminate\Support\Facades\Route;

Route::prefix("organizations/{organization}/calls")
    ->whereNumber("organization")
    ->group(function (): void {
        Route::get("", [CallController::class, "index"])->name("calls.index");
        Route::get("{call}", [CallController::class, "show"])
            ->whereNumber("call")
            ->name("calls.show");
        Route::post("fixture-replays", [CallController::class, "replay"])->name("calls.replay");
    });
