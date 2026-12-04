<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Http;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class ValidateRouteIdentifiers
{
    public function handle(Request $request, Closure $next): Response
    {
        $route = $request->route();
        foreach ($route->parameters() as $name => $value) {
            // Laravel's whereNumber constraint checks digits, but accepts integers larger than a database key.
            if (($route->wheres[$name] ?? null) !== '[0-9]+') {
                continue;
            }

            $id = ltrim($value, '0');
            $positiveInteger = filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            abort_if($positiveInteger === false, 404);
            $route->setParameter($name, $id);
        }

        return $next($request);
    }
}
