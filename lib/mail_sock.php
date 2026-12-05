<?php
// phpn: SMTP transport for Phpn\Mail without a TLS library — unencrypted SMTP only.
// TLS (MAIL_ENCRYPTION=tls/ssl) needs mbedTLS: tools/build-mbedtls.sh for the target (see docs/server/mail.md).

namespace Phpn\Mail;

function __mail_tls_open(string $host, int $port, float $timeout, string $starttls): int|string
{
    return 'TLS is not available in this build: build mbedTLS for the target (tools/build-mbedtls.sh) or set MAIL_ENCRYPTION=none for a local relay';
}

function __mail_tls_read(int $c): string|false
{
    return false;
}

function __mail_tls_write(int $c, string $data): bool
{
    return false;
}

function __mail_tls_close(int $c): void
{
}
