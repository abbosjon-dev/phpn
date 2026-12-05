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

/** async (http()->async()): one worker thread per request (runtime/mod_fetch_thread.c) — returns a request id */
function __fetch_start(string $method, string $url, array $headers, ?string $body, float $timeout): int
{
    $https = str_starts_with($url, 'https://');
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
