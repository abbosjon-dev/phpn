<?php
// phpn: http() transporti — https:// mbedTLS orqali (Android, Windows), http:// socket orqali.

namespace Phpn\Net;

function __fetch_send(string $method, string $url, array $headers, ?string $body, float $timeout): array
{
    if (!str_starts_with($url, 'https://')) {
        return __fetch_sock($method, $url, $headers, $body, $timeout);
    }
    [$host, $port, $req] = __fetch_build($method, $url, $headers, $body, 443);
    $c = __tls_connect($host, $port, $timeout);
    if (is_string($c)) {
        throw new FetchError("$c ($host:$port)", 0);
    }
    __tls_write($c, $req);
    $raw = '';
    while (true) {
        $chunk = __tls_read($c, 65536);
        if ($chunk === false || $chunk === '') {
            break;
        }
        $raw .= $chunk;
    }
    __tls_close($c);
    return __fetch_parse($raw, $url);
}
