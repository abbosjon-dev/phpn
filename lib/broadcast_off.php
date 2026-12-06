<?php
// phpn kit (server) without Phpn\Broadcast (src/Driver.php picks this file or lib/kit_broadcast.php)

/** message to WebSocket clients: broadcast('/live', ['type' => 'updated']) — returns the number sent */
function broadcast(string $path, mixed $data): int
{
    $s = \Phpn\Web\Site::$server;
    return $s === null ? 0 : $s->broadcast($path, is_string($data) ? $data : json_encode($data, JSON_UNESCAPED_UNICODE));
}
