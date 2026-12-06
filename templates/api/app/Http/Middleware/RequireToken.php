<?php

namespace App\Http\Middleware;

use Phpn\Http\Request;

/** write routes: "Authorization: Bearer <token>"; the token is API_TOKEN (default: dev-token — set your own!) */
class RequireToken
{
    public static function handle(Request $r, callable $next): mixed
    {
        if (!hash_equals((string)env('API_TOKEN', 'dev-token'), bearer($r) ?? '')) {
            abort(401, 'Missing or wrong API token');
        }
        return $next($r);
    }
}
