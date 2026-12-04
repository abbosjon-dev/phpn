<?php

namespace App\Http;

use Phpn\Http\Request;
use Phpn\Http\Response;

/** middleware: checks the X-Api-Key header */
class ApiKey
{
    public static function handle(Request $r, callable $next): Response
    {
        if ($r->header('x-api-key') !== 'secret') {
            abort(401);
        }
        return $next($r);
    }
}
