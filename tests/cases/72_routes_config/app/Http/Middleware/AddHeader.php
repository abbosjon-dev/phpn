<?php

namespace App\Http\Middleware;

use Phpn\Http\Request;

/** global middleware: runs around every request */
class AddHeader
{
    public static function handle(Request $r, callable $next): mixed
    {
        $res = $next($r);
        return $res->header('X-App', (string)config('app.name'));
    }
}
