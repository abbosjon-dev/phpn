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

/** web target (browser fetch/WebSocket, see fetch_web.php) */
function __net_web(): bool
{
    return false;
}

function __ws_op(string $op, int $id = 0, string $data = ''): mixed
{
    return null;
}
