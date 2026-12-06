<?php
// phpn kit (server): broadcast(), event() — lib/Broadcast.php

/**
 * broadcast(new OrderShipped($order))->toOthers() — a ShouldBroadcast event to its channels (sent after the request);
 * broadcast('/live', ['type' => 'updated']) — a message to the clients of one of your WebSocket routes (sent now,
 * returns the number of clients of this process that got it)
 */
function broadcast(string|object $event, mixed $data = null): mixed
{
    if (is_object($event)) {
        return \Phpn\Broadcast::event($event);
    }
    $s = \Phpn\Web\Site::$server;
    return $s === null ? 0 : $s->broadcast($event, is_string($data) ? $data : json_encode($data, JSON_UNESCAPED_UNICODE));
}

/** event(new OrderShipped($order)): runs the Event::listen() listeners; a ShouldBroadcast event is also broadcast */
function event(object $event): void
{
    \Phpn\Event::dispatch($event);
}
