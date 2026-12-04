<?php

declare(strict_types=1);

use App\Modules\Compliance\ComplianceController;
use Illuminate\Support\Facades\Route;

Route::prefix('organizations/{organization}/compliance')->whereNumber('organization')->controller(ComplianceController::class)->group(function (): void {
    Route::get('consents', 'consents');
    Route::post('consents', 'grant');
    Route::post('consents/{consent}/revoke', 'revoke')->whereNumber('consent');
    Route::get('suppressions', 'suppressions');
    Route::post('suppressions/import', 'import');
    Route::post('blacklist/import', 'importBlacklist');
    Route::get('suppressions/removals', 'removals');
    Route::post('suppressions/removals', 'remove');
    Route::post('blacklist/removals', 'remove')->name('compliance.blacklist.remove');
    Route::post('eligibility', 'eligibility');
    Route::get('retention-review', 'retention');
});
