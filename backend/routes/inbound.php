<?php

declare(strict_types=1);

use App\Modules\Inbound\InboundController;
use App\Modules\Inbound\NumberImportController;
use App\Modules\Workspace\ResourcePreferenceController;
use Illuminate\Support\Facades\Route;

Route::prefix("organizations/{organization}/inbound")
    ->whereNumber("organization")
    ->group(function (): void {
        Route::get("destinations", [InboundController::class, "destinations"])->name(
            "inbound.destinations.index",
        );
        Route::post("destinations", [InboundController::class, "register"])->name(
            "inbound.destinations.store",
        );
        Route::post('destinations/number-import', NumberImportController::class)->name('inbound.destinations.import');
        Route::get('number-routing-options', [InboundController::class, 'numberRoutingOptions'])->name('inbound.numbers.routing-options');
        Route::post("destinations/{destination}/approval", [InboundController::class, "approve"])
            ->whereNumber("destination")
            ->name("inbound.destinations.approve");
        Route::delete("destinations/{destination}/approval", [InboundController::class, "revoke"])
            ->whereNumber("destination")
            ->name("inbound.destinations.revoke");
        Route::delete('destinations/{destination}', [InboundController::class, 'remove'])->whereNumber('destination')->name('inbound.destinations.remove');
        Route::get('destinations/{record}/settings', ResourcePreferenceController::class)->whereNumber('record')->name('inbound.preferences.read');
        Route::put('destinations/{record}/settings', ResourcePreferenceController::class)->whereNumber('record')->name('inbound.preferences.save');
        Route::get("flows", [InboundController::class, "flows"])->name("inbound.flows.index");
        Route::post("flows", [InboundController::class, "storeFlow"])->name("inbound.flows.store");
        Route::patch("flows/{flow}", [InboundController::class, "storeFlow"])
            ->whereNumber("flow")
            ->name("inbound.flows.update");
        Route::get("history", [InboundController::class, "history"])->name("inbound.history");
    });
