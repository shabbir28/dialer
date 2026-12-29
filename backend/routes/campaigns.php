<?php

declare(strict_types=1);

use App\Modules\Campaigns\CampaignAssignmentController;
use App\Modules\Campaigns\CampaignTransferContactController;
use App\Modules\Campaigns\CampaignTransferController;
use App\Modules\ConfigurationReview\RegistryController;
use Illuminate\Support\Facades\Route;

Route::prefix('organizations/{organization}/campaigns')->whereNumber('organization')->name('campaigns.')->controller(RegistryController::class)->group(function (): void {
    Route::get('', 'index')->name('index');
    Route::post('', 'store')->name('store');
    Route::prefix('{record}')->whereNumber('record')->group(function (): void {
        Route::patch('', 'update')->name('update');
        Route::delete('', 'archive')->name('archive');
        Route::delete('permanent', 'destroy')->name('destroy');
        Route::post('clone', 'clone')->name('clone');
        Route::get('comparison', 'comparison')->name('comparison');
        Route::get('versions', 'versions')->name('versions');
        Route::post('versions', 'draft')->name('draft');
        Route::post('versions/{version}/approve', 'review')->whereNumber('version')->name('approve');
        Route::post('versions/{version}/publish', 'review')->whereNumber('version')->name('publish');
    });
});

Route::prefix('organizations/{organization}/campaign-assignments')->whereNumber('organization')->name('campaign-assignments.')
    ->controller(CampaignAssignmentController::class)->group(function (): void {
        Route::get('', 'index')->name('index');
        Route::put('{user}', 'update')->whereNumber('user')->name('update');
    });

Route::prefix('organizations/{organization}/campaign-transfers')->whereNumber('organization')->name('campaign-transfers.')
    ->controller(CampaignTransferController::class)->group(function (): void {
        Route::get('', 'index')->name('index');
        Route::put('{source}', 'update')->whereNumber('source')->name('update');
        Route::delete('{source}', 'destroy')->whereNumber('source')->name('destroy');
    });

Route::prefix('organizations/{organization}/campaign-transfer-contacts')->whereNumber('organization')->name('campaign-transfer-contacts.')
    ->controller(CampaignTransferContactController::class)->group(function (): void {
        Route::get('', 'index')->name('index');
        Route::put('{source}', 'update')->whereNumber('source')->name('update');
    });
