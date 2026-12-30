<?php

declare(strict_types=1);

use App\Modules\Leads\LeadController;
use App\Modules\Workspace\ResourcePreferenceController;
use Illuminate\Support\Facades\Route;

Route::prefix('organizations/{organization}/lead-lists/{list}/vicidial')->whereNumber(['organization', 'list'])->controller(\App\Modules\Leads\ListVicidialController::class)->group(function (): void {
    Route::get('', 'show');
    Route::put('', 'update');
    Route::post('reset', 'reset');
    Route::get('stats', 'stats');
});
Route::get('organizations/{organization}/lead-source', [\App\Modules\Leads\LeadBulkController::class, 'source'])->whereNumber('organization');
Route::put('organizations/{organization}/lead-source', [\App\Modules\Leads\LeadBulkController::class, 'setSource'])->whereNumber('organization');
Route::get('organizations/{organization}/vicidial-link', [\App\Modules\Leads\LeadBulkController::class, 'vicidial'])->whereNumber('organization');
Route::put('organizations/{organization}/vicidial-link', [\App\Modules\Leads\LeadBulkController::class, 'setVicidial'])->whereNumber('organization');
Route::get('organizations/{organization}/lead-search', [LeadController::class, 'search'])->whereNumber('organization');
Route::get('organizations/{organization}/lead-search/hopper', \App\Modules\Leads\LeadHopperController::class)->whereNumber('organization');
Route::prefix('organizations/{organization}/lead-lists/{record}/settings')->whereNumber(['organization','record'])->group(function (): void {
    Route::get('', ResourcePreferenceController::class)->name('lists.preferences.read');
    Route::put('', ResourcePreferenceController::class)->name('lists.preferences.save');
});
Route::post('organizations/{organization}/lead-search', [LeadController::class, 'search'])->whereNumber('organization');
Route::post('organizations/{organization}/lead-search/calls', \App\Modules\Leads\LeadCallSearchController::class)->whereNumber('organization');

Route::prefix('organizations/{organization}/lead-lists')->whereNumber('organization')->controller(LeadController::class)->group(function (): void {
    Route::get('', 'lists');
    Route::post('', 'createList');
    Route::get('next-id', 'nextListId');
    Route::prefix('{list}')->whereNumber('list')->group(function (): void {
        Route::patch('', 'rename');
        Route::delete('', 'archiveList');
        Route::delete('permanent', 'destroyList');
        Route::get('records', 'records');
        Route::post('records', 'createRecord');
        Route::get('records/{lead}', 'show')->whereNumber('lead');
        Route::patch('records/{lead}', 'edit')->whereNumber('lead');
        Route::delete('records/{lead}', 'archiveRecord')->whereNumber('lead');
        Route::post('imports', 'import');
        Route::post('bulk-imports', [\App\Modules\Leads\LeadBulkController::class, 'bulk']);
        Route::put('campaign', [\App\Modules\Leads\LeadBulkController::class, 'campaign']);
        Route::put('vendor', [\App\Modules\Leads\LeadBulkController::class, 'vendor']);
        Route::put('active', [\App\Modules\Leads\LeadBulkController::class, 'activate']);
        Route::put('consent', [\App\Modules\Leads\LeadBulkController::class, 'consent']);
        Route::put('dial-order', [\App\Modules\Leads\LeadBulkController::class, 'dialOrder']);
        Route::get('comparison', 'comparison');
    });
});
