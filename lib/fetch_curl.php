<?php
// phpn: http() transport — https:// via libcurl, http:// via sockets.

namespace Phpn\Net;

function __fetch_send(string $method, string $url, array $headers, ?string $body, float $timeout): array
{
    if (!str_starts_with($url, 'https://')) {
        return __fetch_sock($method, $url, $headers, $body, $timeout);
    }
    $h = curl_init($url);
    $hl = [];
    foreach ($headers as $k => $v) {
        $hl[] = "$k: $v";
    }
    curl_setopt($h, CURLOPT_CUSTOMREQUEST, $method);
    curl_setopt($h, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($h, CURLOPT_HEADER, true);
    curl_setopt($h, CURLOPT_HTTPHEADER, $hl);
    curl_setopt($h, CURLOPT_TIMEOUT, (int)ceil($timeout));
    curl_setopt($h, CURLOPT_FOLLOWLOCATION, true);
    if ($body !== null) {
        curl_setopt($h, CURLOPT_POSTFIELDS, $body);
    }
    $raw = curl_exec($h);
    if ($raw === false) {
        $e = curl_error($h);
        curl_close($h);
        throw new FetchError("Network error: $e", 0);
    }
    $status = (int)curl_getinfo($h, CURLINFO_RESPONSE_CODE);
    $hs = (int)curl_getinfo($h, CURLINFO_HEADER_SIZE);
    curl_close($h);
    $hd = [];
    foreach (explode("\r\n", substr((string)$raw, 0, $hs)) as $l) {
        $c = strpos($l, ':');
        if ($c !== false) {
            $hd[strtolower(trim(substr($l, 0, $c)))] = trim(substr($l, $c + 1));
        }
    }
    return [$status, $hd, substr((string)$raw, $hs)];
}

/** async (http()->async()): curl_multi, http:// and https://, advanced by the event loop — returns a request id */
function __fetch_start(string $method, string $url, array $headers, ?string $body, float $timeout): int
{
    $hl = [];
    foreach ($headers as $k => $v) {
        $hl[] = "$k: $v";
    }
    return __curl_async_start($method, $url, $hl, $body, $timeout);
}

/** null while in flight, then [status, headers, body, error] (status 0 — network error) */
function __fetch_poll(int $id, string $url): ?array
{
    $r = __curl_async_poll($id);
    if ($r === null) {
        return null;
    }
    if (is_string($r) || $r[3] !== '') {
        return [0, [], '', 'Network error: ' . (is_string($r) ? $r : $r[3])];
    }
    return [(int)$r[0], __fetch_headers((string)$r[1]), (string)$r[2], ''];
}

function __fetch_cancel(int $id): void
{
    __curl_async_cancel($id);
}

/** console wait(): sleep until a socket is ready (at most $ms) */
function __fetch_idle(int $ms): void
{
    __curl_async_wait($ms);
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

/** HTTP/2 request over libcurl (APNs accepts only HTTP/2) — [status, headers, body] */
function __fetch_send_h2(string $method, string $url, array $headers, ?string $body, float $timeout): array
{
    $h = curl_init($url);
    $hl = [];
    foreach ($headers as $k => $v) {
        $hl[] = "$k: $v";
    }
    curl_setopt($h, CURLOPT_CUSTOMREQUEST, $method);
    curl_setopt($h, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($h, CURLOPT_HEADER, true);
    curl_setopt($h, CURLOPT_HTTPHEADER, $hl);
    curl_setopt($h, CURLOPT_TIMEOUT, (int)ceil($timeout));
    curl_setopt($h, CURLOPT_HTTP_VERSION, CURL_HTTP_VERSION_2_0);
    if ($body !== null) {
        curl_setopt($h, CURLOPT_POSTFIELDS, $body);
    }
    $raw = curl_exec($h);
    if ($raw === false) {
        $e = curl_error($h);
        throw new FetchError("Network error: $e", 0);
    }
    $status = (int)curl_getinfo($h, CURLINFO_RESPONSE_CODE);
    $hs = (int)curl_getinfo($h, CURLINFO_HEADER_SIZE);
    $hd = [];
    foreach (explode("\r\n", substr((string)$raw, 0, $hs)) as $l) {
        $c = strpos($l, ':');
        if ($c !== false) {
            $hd[strtolower(trim(substr($l, 0, $c)))] = trim(substr($l, $c + 1));
        }
    }
    return [$status, $hd, substr((string)$raw, $hs)];
}
