<?php

declare(strict_types=1);

namespace App\Modules\Identity;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Laravel\Sanctum\Sanctum;

final class IdentityServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->make('config')->set([
            'auth.defaults.guard' => 'web', 'auth.providers.users.model' => User::class,
            'sanctum.routes' => false, 'session.driver' => 'database', 'session.connection' => 'pgsql',
            'session.cookie' => 'dialer_session', 'session.http_only' => true, 'session.domain' => null,
            'session.same_site' => 'lax', 'session.lifetime' => 120, 'session.encrypt' => true,
        ]);
    }

    public function boot(Router $router): void
    {
        Sanctum::usePersonalAccessTokenModel(\App\Modules\Integrations\ClientToken::class);
        Gate::policy(User::class, UserPolicy::class);
        // Interactive routes require a session. Stateless integration routes manage their own bearer scope.
        Sanctum::getAccessTokenFromRequestUsing(static function (Request $request): ?string {
            $token = $request->bearerToken();
            $headerKey = $request->header('X-API-Key');
            if ($headerKey !== null && $request->is('api/v1/call-control/*')) {
                if ($request->hasHeader('Authorization') && $token !== $headerKey) {
                    return null;
                }
                $token = $headerKey;
            }
            if ($request->hasSession() || !is_string($token) || strlen($token) > 256) {
                return null;
            }
            if (preg_match('/\Ack_[a-f0-9]{10}_[a-f0-9]{48}\z/D', $token)) {
                return $token;
            }
            // Existing ID-prefixed Sanctum credentials remain usable until expiry or revocation.
            $parts = explode('|', $token, 2);
            if (count($parts) !== 2 || $parts[1] === '' || !ctype_digit($parts[0])
                || filter_var($parts[0], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false) {
                return null;
            }
            return $token;
        });
        $router->aliasMiddleware('identity.session', RequireCurrentSession::class);
        RateLimiter::for('identity-login', function (Request $request): array {
            $email = $request->input('email');
            $principal = is_string($email) ? strtolower(trim($email)) : '';

            return [
                Limit::perMinute(30)->by('login-ip:'.$request->ip()),
                Limit::perMinute(5)->by('login-account:'.hash_hmac('sha256', $principal, config('app.key'))),
            ];
        });
        if ($this->app->runningInConsole()) {
            $this->commands([CreateLabUser::class, ProvisionTeamAccounts::class]);
        }
    }
}
