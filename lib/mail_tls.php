<?php
// phpn: SMTP over TLS for Phpn\Mail (smtp driver) — mbedTLS (runtime/mod_tls.c).
// Implicit TLS (port 465) and STARTTLS (port 587: the plain-text greeting, EHLO and STARTTLS happen in C before the handshake).

namespace Phpn\Mail;

/** a TLS connection id, or an error message; $starttls — the EHLO name for STARTTLS ('' — implicit TLS) */
function __mail_tls_open(string $host, int $port, float $timeout, string $starttls): int|string
{
    return $starttls === '' ? __tls_connect($host, $port, $timeout) : __tls_connect($host, $port, $timeout, "smtp:$starttls");
}

function __mail_tls_read(int $c): string|false
{
    return __tls_read($c, 8192);
}

function __mail_tls_write(int $c, string $data): bool
{
    return __tls_write($c, $data) !== false;
}

function __mail_tls_close(int $c): void
{
    __tls_close($c);
}
