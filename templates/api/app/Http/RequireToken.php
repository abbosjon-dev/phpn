<?php

namespace App\Http;

use Phpn\Http\Request;

/** write routes: "Authorization: Bearer <token>"; the token is API_TOKEN (default: dev-token — set your own!) */
class RequireToken
{
    public static function handle(Request $r, callable $next): mixed
    {
        if ($r->header('authorization') !== 'Bearer ' . (getenv('API_TOKEN') ?: 'dev-token')) {
            abort(401, 'Missing or wrong API token');
        }
        return $next($r);
    }
}
