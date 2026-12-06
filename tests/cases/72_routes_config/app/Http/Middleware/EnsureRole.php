<?php

namespace App\Http\Middleware;

use Phpn\Http\Request;
use Phpn\Http\Response;

/** 'role:admin,owner' — the X-Role header must be one of the given roles */
class EnsureRole
{
    public static function handle(Request $r, callable $next, string ...$roles): mixed
    {
        if (!in_array((string)$r->header('x-role'), $roles, true)) {
            return Response::json(['error' => 'Forbidden', 'need' => $roles], 403);
        }
        return $next($r);
    }
}
