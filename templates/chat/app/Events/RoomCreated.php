<?php

namespace App\Events;

use App\Models\Room;
use Phpn\Broadcasting\Channel;
use Phpn\Broadcasting\Dispatchable;
use Phpn\Broadcasting\ShouldBroadcast;

/** a new room, to every client: the public channel "rooms" */
class RoomCreated implements ShouldBroadcast
{
    use Dispatchable;

    public function __construct(public Room $room)
    {
    }

    public function broadcastOn(): Channel
    {
        return new Channel('rooms');
    }
}
