<?php
// phpn: http() yordamchisi

/** HTTP klient: http('http://localhost:8080')->get('/api/vazifalar', cache: true) */
function http(string $base = ''): \Phpn\Net\Client
{
    return \Phpn\Net\Client::for($base);
}

/** WebSocket mijoz: ws('ws://127.0.0.1:8080/jonli')->on(fn ($x) => ...) */
function ws(string $url, bool $json = true): \Phpn\Net\Ws
{
    return new \Phpn\Net\Ws($url, $json);
}
