<?php

namespace App\Http\Middleware;

use Phpn\Http\Request;

/** route middleware: marks the response */
class Stamp
{
    public static function handle(Request $r, callable $next): mixed
    {
        return $next($r)->header('X-Stamp', 'yes');
    }
}
