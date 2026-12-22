<?php

declare(strict_types=1);

use App\Modules\Campaigns\CampaignDidController;
use Illuminate\Support\Facades\Route;

Route::get('organizations/{organization}/unassigned-dids', [CampaignDidController::class, 'unassigned'])->whereNumber('organization')->name('campaign-dids.unassigned');

Route::get('organizations/{organization}/next-extension', [CampaignDidController::class, 'nextExtension'])->whereNumber('organization')->name('campaign-dids.next-extension');

Route::controller(CampaignDidController::class)->prefix('organizations/{organization}/campaign-dids')->whereNumber('organization')->group(function (): void {
    Route::get('', 'index')->name('campaign-dids.index');
    Route::post('', 'store')->name('campaign-dids.store');
    Route::patch('{did}', 'update')->whereNumber('did')->name('campaign-dids.update');
    Route::delete('{did}', 'destroy')->whereNumber('did')->name('campaign-dids.destroy');
});
