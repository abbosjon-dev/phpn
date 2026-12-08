<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** route middleware with a parameter: `token:secret` */
class RequireToken
{
    public function handle(Request $request, Closure $next, string $expected = 'secret')
    {
        if ($request->header('X-Token') !== $expected) {
            return new JsonResponse(['message' => 'Unauthenticated.'], 401);
        }
        $request->attributes->set('token_ok', true);
        return $next($request);
    }
}
