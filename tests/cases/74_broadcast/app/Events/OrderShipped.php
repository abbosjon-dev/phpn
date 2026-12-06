<?php

namespace App\Events;

use Phpn\Broadcasting\Dispatchable;
use Phpn\Broadcasting\InteractsWithSockets;
use Phpn\Broadcasting\PrivateChannel;
use Phpn\Broadcasting\ShouldBroadcast;

/** broadcast as "App\Events\OrderShipped" with its public properties: {"order": 1, "status": "shipped"} */
class OrderShipped implements ShouldBroadcast
{
    use Dispatchable, InteractsWithSockets;

    public function __construct(public int $order, public string $status)
    {
    }

    public function broadcastOn(): array
    {
        return [new PrivateChannel("orders.{$this->order}")];
    }
}
