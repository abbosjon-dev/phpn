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

/** async (http()->async()): one worker thread per request (runtime/mod_fetch_thread.c) — returns a request id */
function __fetch_start(string $method, string $url, array $headers, ?string $body, float $timeout): int
{
    $https = str_starts_with($url, 'https://');
    if ($https) {
        throw new FetchError("HTTPS is not supported on this platform yet: $url", 0);
    }
    [$host, $port, $req] = __fetch_build($method, $url, $headers, $body, $https ? 443 : 80);
    return __fetch_thread_start($host, $port, $https, $req, $timeout);
}

/** null while in flight, then [status, headers, body, error] (status 0 — network error) */
function __fetch_poll(int $id, string $url): ?array
{
    $r = __fetch_thread_poll($id);
    if ($r === null) {
        return null;
    }
    if (!$r[0]) {
        return [0, [], '', (string)$r[1]];
    }
    try {
        [$st, $hd, $b] = __fetch_parse((string)$r[1], $url);
    } catch (FetchError $e) {
        return [0, [], '', $e->getMessage()];
    }
    return [$st, $hd, $b, ''];
}

function __fetch_cancel(int $id): void
{
    __fetch_thread_cancel($id);
}

function __fetch_idle(int $ms): void
{
    usleep($ms * 1000);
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

/** HTTP/2 request (APNs needs it): not available on this transport — Phpn\Push takes a transport closure instead */
function __fetch_send_h2(string $method, string $url, array $headers, ?string $body, float $timeout): array
{
    throw new FetchError('HTTP/2 is not available on this target (only native builds with libcurl have it): set Push::$transport', 0);
}
