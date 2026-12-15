<?php

declare(strict_types=1);

use App\Modules\AdminRecords\AdminRecordController;
use Illuminate\Support\Facades\Route;

foreach ([
    'phones' => 'phone', 'carriers' => 'carrier', 'servers' => 'server', 'shifts' => 'shift', 'conf-templates' => 'template', 'conferences' => 'conference',
    'screen-labels' => 'screen_label', 'screen-colors' => 'screen_color', 'system-statuses' => 'system_status', 'status-groups' => 'status_group',
    'cid-groups' => 'cid_group', 'voicemail' => 'voicemail', 'music-on-hold' => 'moh', 'vm-message-groups' => 'vm_group',
    'settings-containers' => 'setting_container', 'ip-lists' => 'ip_list', 'queue-groups' => 'queue_group', 'phone-aliases' => 'phone_alias', 'group-aliases' => 'group_alias', 'campaign-groups' => 'campaign_group',
] as $path => $kind) {
    Route::prefix('organizations/{organization}/admin/'.$path)->whereNumber('organization')->controller(AdminRecordController::class)->group(function () use ($path, $kind): void {
        Route::get('', 'index')->name('admin.'.$path.'.index')->defaults('kind', $kind);
        Route::post('', 'store')->name('admin.'.$path.'.store')->defaults('kind', $kind);
        Route::get('schema', 'schema')->name('admin.'.$path.'.schema')->defaults('kind', $kind);
        Route::get('{code}', 'show')->name('admin.'.$path.'.show')->defaults('kind', $kind);
        Route::put('{code}', 'update')->name('admin.'.$path.'.update')->defaults('kind', $kind);
        Route::delete('{code}', 'destroy')->name('admin.'.$path.'.destroy')->defaults('kind', $kind);
    });
}
