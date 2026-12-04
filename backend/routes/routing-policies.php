<?php

declare(strict_types=1);

use App\Modules\RoutingPolicy\RoutingController;
use Illuminate\Support\Facades\Route;

Route::prefix("organizations/{organization}/routing-policies")
    ->whereNumber("organization")
    ->group(function (): void {
        Route::get("", [RoutingController::class, "index"])->name("routing.index");
        Route::post("", [RoutingController::class, "save"])->name("routing.store");
        Route::get("{policy}/versions", [RoutingController::class, "versions"])
            ->whereNumber("policy")
            ->name("routing.versions");
        Route::post("{policy}/versions", [RoutingController::class, "save"])
            ->whereNumber("policy")
            ->name("routing.revise");
        Route::get("{policy}/simulations", [RoutingController::class, "simulations"])
            ->whereNumber("policy")
            ->name("routing.traces");
        Route::post("{policy}/simulations", [RoutingController::class, "evaluate"])
            ->whereNumber("policy")
            ->name("routing.simulate");
    });
