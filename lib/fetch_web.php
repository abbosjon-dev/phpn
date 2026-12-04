<?php
// phpn: http() transport — WebAssembly: the browser's fetch() (http:// and https://, CORS rules apply);
// ws() uses the browser WebSocket (ws:// and wss://). runtime/mod_web_net.c

namespace Phpn\Net;

function __fetch_send(string $method, string $url, array $headers, ?string $body, float $timeout): array
{
    $hs = '';
    foreach ($headers as $k => $v) {
        $hs .= "$k: $v\n";
    }
    $r = __fetch_web($method, $url, $hs, $body, $timeout);
    if (is_string($r)) {
        throw new FetchError("Network error: $r ($url)", 0);
    }
    return $r;
}

/** web target: ws() uses the browser WebSocket, the cache and queue live in /data (IndexedDB) */
function __net_web(): bool
{
    return true;
}

function __ws_op(string $op, int $id = 0, string $data = ''): mixed
{
    return __ws_web_op($op, $id, $data);
}
