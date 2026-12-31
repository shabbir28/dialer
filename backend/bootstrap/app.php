<?php

declare(strict_types=1);

use App\Modules\Foundation\Http\ApiErrors;
use App\Modules\Foundation\Http\RequestContext;
use App\Modules\Foundation\Http\ValidateRouteIdentifiers;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Support\Env;
use Symfony\Component\Console\Input\ArgvInput;

$app = Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        api: __DIR__.'/../routes/api.php',
        apiPrefix: 'api/v1',
        commands: __DIR__.'/../routes/console.php',
        then: static function (): void {
            \Illuminate\Support\Facades\Route::get('/internal/network-access', static fn () => response()->noContent())
                ->middleware(\App\Modules\SystemAdmin\EnforceIpAccess::class);
            // The access link: open to every network (that is its purpose); only its secret token and a super admin's sign-in add one.
            \Illuminate\Support\Facades\Route::match(['GET', 'POST'], '/access/{token}', \App\Modules\SystemAdmin\AccessPortalController::class)
                ->where('token', '[A-Za-z0-9]{40}')->name('network.access-portal');
        },
    )
    ->withCommands([\App\Modules\SystemAdmin\RecoverIpAccess::class])
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->prepend(RequestContext::class);
        $middleware->prependToGroup('api', ValidateRouteIdentifiers::class);
        $middleware->prependToGroup('api', \App\Modules\SystemAdmin\EnforceIpAccess::class);
        $middleware->redirectGuestsTo(static fn () => null);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(fn () => true);
        $exceptions->render(ApiErrors::render(...));
        $exceptions->report(ApiErrors::report(...))->stop();
    })
    ->create();

$cliEnvironment = $app->runningInConsole() ? (new ArgvInput())->getParameterOption('--env') : false;
if (($cliEnvironment ?: Env::get('APP_ENV')) === 'testing' && ! is_file($app->environmentPath().'/.env.testing')) {
    // A missing testing file must never fall back to the developer's private database credentials.
    $app->loadEnvironmentFrom('.env.testing');
}

return $app;
