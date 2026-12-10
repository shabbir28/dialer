<?php

declare(strict_types=1);

use App\Modules\Identity\SessionController;
use App\Modules\Identity\UserController;
use App\Modules\Identity\UserSettingsController;
use App\Modules\Identity\UserActivityController;
use App\Modules\Identity\OrganizationRoleController;
use App\Modules\Identity\PlatformRoleController;
use Illuminate\Support\Facades\Route;

Route::middleware('web')->name('identity.')->group(function (): void {
    Route::get('auth/csrf', [SessionController::class, 'csrf'])->name('csrf');
    Route::post('auth/login', [SessionController::class, 'login'])->middleware('throttle:identity-login')->name('login');
    Route::middleware(['auth:sanctum', 'identity.session'])->group(function (): void {
        Route::get('security/ip-allowlist', [\App\Modules\SystemAdmin\IpAccessController::class, 'show'])->name('network.show');
        Route::put('security/ip-allowlist', [\App\Modules\SystemAdmin\IpAccessController::class, 'update'])->name('network.update');
        Route::get('auth/me', [SessionController::class, 'me'])->name('me');
        Route::post('auth/logout', [SessionController::class, 'logout'])->name('logout');
        Route::get('identity/roles', [PlatformRoleController::class, 'index'])->name('roles.index');
        Route::post('identity/roles', [PlatformRoleController::class, 'store'])->name('roles.store');
        Route::patch('identity/roles/{role}', [PlatformRoleController::class, 'update'])->where('role', '[1-9][0-9]{0,17}')->name('roles.update');
        Route::delete('identity/roles/{role}', [PlatformRoleController::class, 'destroy'])->where('role', '[1-9][0-9]{0,17}')->name('roles.destroy');
        Route::get('identity/users', [UserController::class, 'index'])->name('users.index');
        Route::post('identity/users', [UserController::class, 'store'])->name('users.store');
        Route::patch('identity/users/{user}', [UserController::class, 'update'])->whereNumber('user')->name('users.update');
        Route::delete('identity/users/{user}', [UserController::class, 'deactivate'])->whereNumber('user')->name('users.deactivate');
        Route::get('identity/users/{user}/stats', [UserActivityController::class, 'stats'])->whereNumber('user')->name('users.stats');
        Route::get('identity/users/{user}/status', [UserActivityController::class, 'status'])->whereNumber('user')->name('users.status');
        Route::get('identity/users/{user}/time-sheet', [UserActivityController::class, 'timeSheet'])->whereNumber('user')->name('users.time-sheet');
        Route::get('identity/users/{user}/settings', [UserSettingsController::class, 'show'])->whereNumber('user')->name('users.settings.show');
        Route::put('identity/users/{user}/settings', [UserSettingsController::class, 'update'])->whereNumber('user')->name('users.settings.update');
        Route::delete('identity/users/{user}/account', [UserController::class, 'destroy'])->whereNumber('user')->name('users.delete');
        Route::post('identity/users/{user}/revoke-sessions', [UserController::class, 'revoke'])->whereNumber('user')->name('users.revoke');
        Route::get('identity/audit', [UserController::class, 'audit'])->name('audit');
        Route::prefix('organizations/{organization}/access-roles')->whereNumber('organization')->group(function (): void {
            Route::get('', OrganizationRoleController::class);
            Route::post('', OrganizationRoleController::class);
            Route::put('{role}', OrganizationRoleController::class)->whereNumber('role');
            Route::delete('{role}', OrganizationRoleController::class)->whereNumber('role');
        });
    });
});
