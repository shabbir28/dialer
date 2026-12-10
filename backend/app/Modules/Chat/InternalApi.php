<?php

declare(strict_types=1);

namespace App\Modules\Chat;

use App\Modules\Identity\User;
use Closure;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Str;
use Throwable;

/**
 * Runs one /api/v1 request on behalf of the signed-in member, through the same routes, middleware, policies and
 * validation as the browser. It reuses the caller's own session, so the assistant can never do more than the member can.
 */
final class InternalApi
{
    /** Sensitive areas the assistant never touches: sign-in, itself, secrets and the browser phone credentials. */
    private const BLOCKED = '#(^|/)(auth|chat|password|passwords|token|tokens|secret|secrets|keys?|webrtc|sessions|call-control|integration-data)(/|$)#i';
    private const MAX_BYTES = 6000;

    public function __construct(private readonly Router $router) {}

    /** @return array{status: int, body: mixed} */
    public function call(Request $origin, User $user, int $organization, string $method, string $path, array $data = [], bool $allowSecret = false): array
    {
        $method = strtoupper($method);
        $denied = $this->denied($method, $path, $organization, $data, $allowSecret);
        if ($denied !== null) {
            return ['status' => 403, 'body' => ['error' => $denied]];
        }
        $server = [
            'HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json', 'HTTP_X_REQUEST_ID' => (string) Str::uuid(),
            'REMOTE_ADDR' => (string) $origin->server->get('REMOTE_ADDR', '127.0.0.1'), 'HTTP_HOST' => $origin->getHttpHost(),
            'HTTPS' => $origin->isSecure() ? 'on' : 'off', 'HTTP_USER_AGENT' => (string) $origin->userAgent(),
            'HTTP_ORIGIN' => (string) $origin->headers->get('Origin', ''), 'HTTP_REFERER' => (string) $origin->headers->get('Referer', ''),
        ];
        // The body must be given explicitly: with a null body PHP would read php://input, which is the member's own chat
        // message, and every sub-request would carry an unexpected "content" field.
        $sub = Request::create($path, $method, $method === 'GET' ? $data : [], [], [], array_filter($server, fn ($v) => $v !== ''),
            $method === 'GET' ? '' : json_encode($data ?: new \stdClass(), JSON_THROW_ON_ERROR));
        $sub->setLaravelSession($origin->session());
        $sub->setUserResolver(fn () => $user);

        $previous = app('request');
        $router = Closure::bind(fn () => [$this->current, $this->currentRequest], $this->router, Router::class)();
        $route = null;
        $action = null;
        try {
            $route = $this->router->getRoutes()->match($sub);
            $action = $route->action;
            // The member's session is already loaded and verified; the sub-request must not start or replace it.
            $route->withoutMiddleware([StartSession::class, EncryptCookies::class, PreventRequestForgery::class, ValidateCsrfToken::class, VerifyCsrfToken::class]);
            app()->instance('request', $sub);
            $response = $this->router->dispatchToRoute($sub);
        } catch (Throwable $failure) {
            $response = app(ExceptionHandler::class)->render($sub, $failure);
        } finally {
            if ($route instanceof Route && $action !== null) {
                $route->action = $action;
            }
            app()->instance('request', $previous);
            Closure::bind(function (array $state): void { [$this->current, $this->currentRequest] = $state; }, $this->router, Router::class)($router);
        }
        $body = json_decode((string) $response->getContent(), true);

        return ['status' => $response->getStatusCode(), 'body' => $body ?? ['raw' => Str::limit((string) $response->getContent(), 300)]];
    }

    /** Why a request is refused before it runs, or null when it may run. */
    public function denied(string $method, string $path, int $organization, array $data, bool $allowSecret = false): ?string
    {
        if (!in_array($method, ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'], true)) {
            return 'Unsupported method.';
        }
        if (preg_match('#^/api/v1/[A-Za-z0-9_\-/.]+$#D', $path) !== 1 || str_contains($path, '..')) {
            return 'The path must be an /api/v1 resource path without a query string.';
        }
        if (preg_match(self::BLOCKED, $path) === 1) {
            return 'This area is not available to the assistant.';
        }
        if (preg_match('#^/api/v1/organizations/(\d+)#', $path, $match) === 1 && (int) $match[1] !== $organization) {
            return 'Only the current workspace can be used.';
        }
        if (!$allowSecret && $this->containsSecret(preg_match('#^/api/v1/identity/users(/\d+)?$#', $path) === 1 ? array_diff_key($data, ['password' => 1]) : $data)) {
            return 'Tokens, API keys and secrets cannot be set through the assistant. Use the page for that.';
        }

        return null;
    }

    private function containsSecret(array $data): bool
    {
        foreach ($data as $key => $value) {
            if (is_string($key) && preg_match('/pass(word|phrase)?|secret|token|api_?key/i', $key) === 1) {
                return true;
            }
            if (is_array($value) && $this->containsSecret($value)) {
                return true;
            }
        }

        return false;
    }

    /** Compact, masked text for the model: phone numbers and emails are shortened and the size is capped. */
    public static function forModel(mixed $body): string
    {
        $text = json_encode(self::mask($body), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '';

        return Str::limit($text, self::MAX_BYTES, '…[truncated]');
    }

    private static function mask(mixed $value, string $key = ''): mixed
    {
        if (is_array($value)) {
            $out = [];
            foreach ($value as $name => $item) {
                $out[$name] = self::mask($item, is_string($name) ? $name : $key);
            }

            return $out;
        }
        if (!is_string($value) || $value === '') {
            return $value;
        }
        if (preg_match('/e-?mail/i', $key) === 1) {
            return preg_replace('/^([^@])[^@]*@/', '$1***@', $value);
        }
        if (preg_match('/phone|mobile|msisdn|number|destination|caller|dnis|ani/i', $key) === 1) {
            $digits = preg_replace('/\D/', '', $value) ?? '';
            return strlen($digits) >= 7 ? str_repeat('*', strlen($digits) - 4).substr($digits, -4) : $value;
        }

        return $value;
    }
}
