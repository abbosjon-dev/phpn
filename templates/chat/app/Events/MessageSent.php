<?php

namespace App\Events;

use App\Models\Message;
use Phpn\Broadcasting\Dispatchable;
use Phpn\Broadcasting\InteractsWithSockets;
use Phpn\Broadcasting\PresenceChannel;
use Phpn\Broadcasting\ShouldBroadcast;

/**
 * A new message, to everyone in the room: the presence channel "chat.{room}" (routes/channels.php), so the clients
 * also see who is online. Sent as "App\Events\MessageSent" with {"message": {...}} — its public properties.
 */
class MessageSent implements ShouldBroadcast
{
    use Dispatchable, InteractsWithSockets;

    public function __construct(public Message $message)
    {
    }

    public function broadcastOn(): PresenceChannel
    {
        return new PresenceChannel("chat.{$this->message->room_id}");
    }
}
