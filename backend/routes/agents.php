<?php

declare(strict_types=1);

use App\Modules\Agents\AgentController;
use Illuminate\Support\Facades\Route;

Route::prefix("organizations/{organization}/agents")
    ->whereNumber("organization")
    ->group(function (): void {
        Route::get("", [AgentController::class, "index"])->name("agents.index");
        Route::post("", [AgentController::class, "store"])->name("agents.store");
        Route::get("{agent}", [AgentController::class, "show"])
            ->whereNumber("agent")
            ->name("agents.show");
        Route::patch("{agent}", [AgentController::class, "update"])
            ->whereNumber("agent")
            ->name("agents.update");
        Route::delete("{agent}", [AgentController::class, "destroy"])
            ->whereNumber("agent")
            ->name("agents.destroy");
        Route::post("{agent}/replay", [AgentController::class, "observe"])
            ->whereNumber("agent")
            ->name("agents.replay");
        Route::post("{agent}/simulations", [AgentController::class, "observe"])
            ->whereNumber("agent")
            ->name("agents.simulate");
    });
