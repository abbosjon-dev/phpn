<?php
// phpn: http() helper

/** HTTP client: http('http://localhost:8080')->get('/api/tasks', cache: true) */
function http(string $base = ''): \Phpn\Net\Client
{
    return \Phpn\Net\Client::for($base);
}

/** WebSocket client: ws('ws://127.0.0.1:8080/live')->on(fn ($x) => ...) */
function ws(string $url, bool $json = true): \Phpn\Net\Ws
{
    return new \Phpn\Net\Ws($url, $json);
}
