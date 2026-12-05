<?php
// phpn kit: bearer() — linked when the program calls bearer() and does not declare its own (src/Driver.php, module "bearer")

/** the Bearer token of the current request ("Authorization: Bearer <token>"), or null; bearer($r) — of a given request */
function bearer(?\Phpn\Http\Request $r = null): ?string
{
    $r ??= \Phpn\RequestContext::$request;
    return $r === null ? null : $r->bearerToken();
}
