<?php
// phpn: http() transport — https:// via mbedTLS (Android, Windows), http:// via sockets.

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

/** web target (browser fetch/WebSocket, see fetch_web.php) */
function __net_web(): bool
{
    return false;
}

function __ws_op(string $op, int $id = 0, string $data = ''): mixed
{
    return null;
}
