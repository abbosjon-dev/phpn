<?php
// phpn kit (server): signed_url(), mailer helpers — see lib/AuthExtra.php, lib/Mail.php

/** a signed URL (HMAC with APP_KEY) for $path; $expires — lifetime in minutes (null — never expires). Checked by the 'signed' middleware */
function signed_url(string $path, ?int $expires = null, array $params = []): string
{
    return \Phpn\URL::signedRoute($path, $params, $expires);
}
