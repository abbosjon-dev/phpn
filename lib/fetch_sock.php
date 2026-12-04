<?php
// phpn: http() transport — sockets only (http://). HTTPS is not available on this target yet.

namespace Phpn\Net;

function __fetch_send(string $method, string $url, array $headers, ?string $body, float $timeout): array
{
    if (str_starts_with($url, 'https://')) {
        throw new FetchError("HTTPS is not supported on this platform yet: $url", 0);
    }
    return __fetch_sock($method, $url, $headers, $body, $timeout);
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
