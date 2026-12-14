<?php

declare(strict_types=1);

use App\Modules\Agents\RemoteAgentController;
use Illuminate\Support\Facades\Route;

Route::prefix('organizations/{organization}/remote-agent-lines')->whereNumber('organization')->controller(RemoteAgentController::class)->group(function (): void {
    Route::get('', 'index')->name('remote-agent-lines.index');
    Route::post('', 'store')->name('remote-agent-lines.store');
    Route::get('{agent}', 'show')->whereNumber('agent')->name('remote-agent-lines.show');
    Route::put('{agent}', 'update')->whereNumber('agent')->name('remote-agent-lines.update');
    Route::delete('{agent}', 'destroy')->whereNumber('agent')->name('remote-agent-lines.destroy');
});
