<?php

namespace App\Http\Middleware;

use Phpn\Http\Request;
use Phpn\Http\Response;

/**
 * /admin middleware: HTTP Basic authentication (the browser asks for a user name and password).
 * Credentials: ADMIN_USER / ADMIN_PASSWORD environment variables (default admin / secret — change them!).
 */
class AdminAuth
{
    public static function handle(Request $r, callable $next): mixed
    {
        $user = (string)env('ADMIN_USER', 'admin');
        $pass = (string)env('ADMIN_PASSWORD', 'secret');
        $given = (string)$r->header('authorization', '');
        if (!str_starts_with($given, 'Basic ') || substr($given, 6) !== base64_encode("$user:$pass")) {
            return new Response("Authentication required\n", 401, [
                'Content-Type' => 'text/plain; charset=utf-8',
                'WWW-Authenticate' => 'Basic realm="__APP_TITLE__ admin"',
            ]);
        }
        return $next($r);
    }
}
