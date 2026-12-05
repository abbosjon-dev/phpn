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

/** async (http()->async()): fetch() runs in the background, the event loop polls its result — returns a request id */
function __fetch_start(string $method, string $url, array $headers, ?string $body, float $timeout): int
{
    $hs = '';
    foreach ($headers as $k => $v) {
        $hs .= "$k: $v\n";
    }
    return __fetch_web_start($method, $url, $hs, $body, $timeout);
}

/** null while in flight, then [status, headers, body, error] (status 0 — network error) */
function __fetch_poll(int $id, string $url): ?array
{
    $r = __fetch_web_poll($id);
    if ($r === null) {
        return null;
    }
    if (is_string($r)) {
        return [0, [], '', "Network error: $r ($url)"];
    }
    return [$r[0], $r[1], $r[2], ''];
}

function __fetch_cancel(int $id): void
{
    __fetch_web_cancel($id);
}

/** console wait(): yield to the browser (or node) so the fetch() promises can settle */
function __fetch_idle(int $ms): void
{
    __ws_web_op('sleep', $ms, '');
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

/** HTTP/2 request (APNs needs it): not available on this transport — Phpn\Push takes a transport closure instead */
function __fetch_send_h2(string $method, string $url, array $headers, ?string $body, float $timeout): array
{
    throw new FetchError('HTTP/2 is not available on this target (only native builds with libcurl have it): set Push::$transport', 0);
}
