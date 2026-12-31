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
        Route::post('security/ip-allowlist/access-link', [\App\Modules\SystemAdmin\IpAccessController::class, 'createAccessLink'])->name('network.access-link.create');
        Route::delete('security/ip-allowlist/access-link', [\App\Modules\SystemAdmin\IpAccessController::class, 'closeAccessLink'])->name('network.access-link.close');
        Route::get('auth/me', [SessionController::class, 'me'])->name('me');
        Route::get('auth/two-factor', [\App\Modules\Identity\TwoFactorController::class, 'show'])->name('two-factor.show');
        Route::middleware('throttle:10,1')->group(function (): void {
            Route::post('auth/two-factor/setup', [\App\Modules\Identity\TwoFactorController::class, 'setup'])->name('two-factor.setup');
            Route::post('auth/two-factor/confirm', [\App\Modules\Identity\TwoFactorController::class, 'confirm'])->name('two-factor.confirm');
            Route::post('auth/two-factor/disable', [\App\Modules\Identity\TwoFactorController::class, 'disable'])->name('two-factor.disable');
        });
        Route::post('identity/users/{user}/two-factor/reset', [\App\Modules\Identity\TwoFactorController::class, 'reset'])->whereNumber('user')->name('users.two-factor-reset');
        Route::post('auth/logout', [SessionController::class, 'logout'])->name('logout');
        Route::get('identity/permissions', [PlatformRoleController::class, 'catalog'])->name('roles.catalog');
        Route::get('identity/roles', [PlatformRoleController::class, 'index'])->name('roles.index');
        Route::post('identity/roles', [PlatformRoleController::class, 'store'])->name('roles.store');
        Route::patch('identity/roles/{role}', [PlatformRoleController::class, 'update'])->where('role', '[1-9][0-9]{0,17}')->name('roles.update');
        Route::delete('identity/roles/{role}', [PlatformRoleController::class, 'destroy'])->where('role', '[1-9][0-9]{0,17}')->name('roles.destroy');
        Route::get('identity/users', [UserController::class, 'index'])->name('users.index');
        Route::post('identity/users', [UserController::class, 'store'])->name('users.store');
        Route::get('identity/users/{user}', [UserController::class, 'show'])->whereNumber('user')->name('users.show');
        Route::patch('identity/users/{user}', [UserController::class, 'update'])->whereNumber('user')->name('users.update');
        Route::delete('identity/users/{user}', [UserController::class, 'deactivate'])->whereNumber('user')->name('users.deactivate');
        Route::get('identity/users/{user}/stats', [UserActivityController::class, 'stats'])->whereNumber('user')->name('users.stats');
        Route::get('identity/users/{user}/status', [UserActivityController::class, 'status'])->whereNumber('user')->name('users.status');
        Route::get('identity/users/{user}/time-sheet', [UserActivityController::class, 'timeSheet'])->whereNumber('user')->name('users.time-sheet');
        Route::get('identity/users/{user}/settings', [UserSettingsController::class, 'show'])->whereNumber('user')->name('users.settings.show');
        Route::put('identity/users/{user}/settings', [UserSettingsController::class, 'update'])->whereNumber('user')->name('users.settings.update');
        Route::delete('identity/users/{user}/account', [UserController::class, 'destroy'])->whereNumber('user')->name('users.delete');
        Route::get('organizations/{organization}/user-dids', \App\Modules\Identity\UserDidsController::class)->whereNumber('organization')->name('users.dids');
        Route::put('organizations/{organization}/user-dids/{user}', [\App\Modules\Identity\UserDidsController::class, 'update'])->whereNumber(['organization', 'user'])->name('users.dids.update');
        Route::post('identity/users/passwords', [UserController::class, 'revealPasswords'])->middleware('throttle:6,1')->name('users.passwords');
        Route::post('identity/users/{user}/password', [UserController::class, 'revealPassword'])->whereNumber('user')->middleware('throttle:6,1')->name('users.password');
        Route::post('identity/users/{user}/suspend', [UserController::class, 'suspend'])->whereNumber('user')->name('users.suspend');
        Route::post('identity/users/{user}/resume', [UserController::class, 'resume'])->whereNumber('user')->name('users.resume');
        Route::get('identity/users/{user}/login-history', [UserController::class, 'loginHistory'])->whereNumber('user')->name('users.login-history');
        Route::get('auth/login-history', [UserController::class, 'myLoginHistory'])->name('login-history');
        Route::post('identity/users/{user}/revoke-sessions', [UserController::class, 'revoke'])->whereNumber('user')->name('users.revoke');
        Route::get('auth/display-settings', [\App\Modules\SystemAdmin\PlatformSettingsController::class, 'display'])->name('display-settings');
        Route::get('auth/sessions', [\App\Modules\Identity\SessionsController::class, 'mine'])->name('sessions.mine');
        Route::post('auth/sessions/revoke-others', [\App\Modules\Identity\SessionsController::class, 'endOthers'])->name('sessions.others');
        Route::delete('auth/sessions/{handle}', [\App\Modules\Identity\SessionsController::class, 'endMine'])->where('handle', '[0-9a-f]{24}')->name('sessions.end');
        Route::get('identity/users/{user}/sessions', [\App\Modules\Identity\SessionsController::class, 'ofUser'])->whereNumber('user')->name('users.sessions');
        Route::delete('identity/users/{user}/sessions/{handle}', [\App\Modules\Identity\SessionsController::class, 'endForUser'])->whereNumber('user')->where('handle', '[0-9a-f]{24}')->name('users.sessions.end');
        Route::get('identity/audit',[UserController::class, 'audit'])->name('audit');
        Route::prefix('organizations/{organization}/access-roles')->whereNumber('organization')->group(function (): void {
            Route::get('', OrganizationRoleController::class);
            Route::post('', OrganizationRoleController::class);
            Route::put('{role}', OrganizationRoleController::class)->whereNumber('role');
            Route::delete('{role}', OrganizationRoleController::class)->whereNumber('role');
        });
    });
});
