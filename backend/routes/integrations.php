<?php

declare(strict_types=1);

use App\Modules\Integrations\IntegrationController;
use Illuminate\Support\Facades\Route;

Route::prefix('organizations/{organization}/integrations')->whereNumber('organization')->name('integrations.')->controller(IntegrationController::class)->group(function (): void {
    Route::get('clients','clients')->name('clients');
    Route::post('clients','issue')->name('client.create');
    Route::patch('clients/{client}','updatePermissions')->whereNumber('client')->name('client.update');
    Route::delete('clients/{client}','revoke')->whereNumber('client')->name('client.revoke');
    Route::get('subscriptions','subscriptions')->name('subscriptions');
    Route::post('subscriptions','createSubscription')->name('subscription.create');
    Route::post('subscriptions/{subscription}/deliveries','enqueue')->whereNumber('subscription')->name('enqueue');
    Route::get('deliveries','deliveries')->name('deliveries');
    Route::get('mappings','mappings')->name('mappings');
    Route::post('mappings','createMapping')->name('mapping.create');
    Route::post('mappings/{mapping}/preview','preview')->whereNumber('mapping')->name('preview');
});
