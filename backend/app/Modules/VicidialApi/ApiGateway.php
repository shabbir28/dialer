<?php

declare(strict_types=1);

namespace App\Modules\VicidialApi;

use App\Modules\Foundation\Http\ApiResponse;
use App\Modules\Identity\AuditTrail;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;

/**
 * The one entry point behind both VICIdial-style endpoints. A call carries function, user, pass and source (GET or POST);
 * the reply is plain text exactly as the VICIdial APIs print it: pipe delimited rows, or SUCCESS:/NOTICE:/ERROR: lines.
 */
final class ApiGateway
{
    private static ?string $dummy = null;

    /** @param class-string $functions a class whose public methods are the functions, with REGISTRY = [function => [min level, permission|null, writes]] */
    public function handle(Request $request, string $api, string $functions): Response
    {
        $params = [];
        foreach ([...$request->query(), ...$request->request->all()] as $key => $value) {
            if (is_string($key) && is_scalar($value)) {
                $params[strtolower($key)] = trim((string) $value);
            }
        }
        $function = strtolower($params['function'] ?? '');
        $registry = $functions::REGISTRY;
        try {
            if ($function === '') {
                throw new ApiFailure('ERROR: NO FUNCTION SPECIFIED');
            }
            if (! isset($registry[$function])) {
                throw new ApiFailure('ERROR: '.$function.' NOT VALID');
            }
            [$level, $permission, $writes] = $registry[$function];
            $call = null;
            if ($function === 'version') {
                $call = new ApiCall(new ApiCredential(['organization_id' => 0, 'username' => '']), $function, $params, (string) $request->ip());
            } else {
                $call = $this->authenticate($params, $function, (string) $request->ip());
                $this->authorize($call, $api, $level, $permission);
                $source = $call->get('source');
                if ($source === '' || strlen($source) > 20) {
                    throw $call->fail('SOURCE IS MISSING OR NOT 1-20 CHARACTERS', $call->caller->username);
                }
            }
            $text = (new $functions($request))->{$function}($call);
            if ($writes && $call->caller->organization_id) {
                AuditTrail::recordFor(null, 'api.'.$api.'.'.$function, 'organization', (string) $call->organization(), ApiResponse::requestId($request), ['field' => $call->caller->username]);
            }
        } catch (ApiFailure $failure) {
            $text = $failure->getMessage();
        } catch (\Throwable $error) {
            // Never print a trace or a dependency message to the caller; the structured log keeps the class only.
            Log::warning('vicidial_api.error', ['function' => $function, 'api' => $api, 'exception' => $error::class]);
            $text = 'ERROR: '.($function ?: 'api').' REQUEST COULD NOT BE COMPLETED';
        }

        return response($text."\n", 200, ['Content-Type' => 'text/plain; charset=UTF-8', 'X-Request-ID' => ApiResponse::requestId($request), 'Cache-Control' => 'no-store']);
    }

    /** @param array<string, string> $params */
    private function authenticate(array $params, string $function, string $ip): ApiCall
    {
        $username = $params['user'] ?? '';
        $password = $params['pass'] ?? '';
        $throttle = 'vicidial-api-fail:'.$ip.'|'.strtolower($username);
        if (RateLimiter::tooManyAttempts($throttle, 10)) {
            throw new ApiFailure('ERROR: auth TOO MANY FAILED ATTEMPTS - try again in '.RateLimiter::availableIn($throttle).' seconds');
        }
        $credential = $username === '' ? null : ApiCredential::query()->where('username', $username)->first();
        // The same work and the same reply for an unknown user and a wrong password.
        $valid = Hash::check($password, $credential?->password_hash ?? (self::$dummy ??= Hash::make(bin2hex(random_bytes(8))))) && $credential !== null && $credential->active;
        if (! $valid || ! $credential->ipAllowed($ip)) {
            RateLimiter::hit($throttle, 300);
            throw new ApiFailure('ERROR: auth USER DOES NOT HAVE PERMISSION TO USE THIS FUNCTION - '.$username.'|'.$function);
        }
        RateLimiter::clear($throttle);
        if ($credential->last_used_at === null || $credential->last_used_at->lt(now()->subMinute())) {
            DB::table('api_credentials')->where('id', $credential->id)->update(['last_used_at' => now()]);
        }

        return new ApiCall($credential, $function, $params, $ip);
    }

    private function authorize(ApiCall $call, string $api, int $level, ?string $permission): void
    {
        $caller = $call->caller;
        $needed = $api === 'agent' ? 'agent_api_access' : 'api_access';
        $denied = ! $caller->allows($needed) || (int) $caller->user_level < $level || ($permission !== null && ! $caller->allows($permission));
        if ($denied) {
            throw new ApiFailure('ERROR: '.$call->function.' USER DOES NOT HAVE PERMISSION TO USE THIS FUNCTION - '.$caller->username.'|'.$call->function);
        }
    }
}
