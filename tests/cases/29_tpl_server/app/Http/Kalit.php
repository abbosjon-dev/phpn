<?php

namespace App\Http;

use Phpn\Http\Request;
use Phpn\Http\Response;

/** oraliq qatlam: X-Kalit sarlavhasi tekshiriladi */
class Kalit
{
    public static function handle(Request $r, callable $next): Response
    {
        if ($r->header('x-kalit') !== 'maxfiy') {
            abort(401);
        }
        return $next($r);
    }
}
