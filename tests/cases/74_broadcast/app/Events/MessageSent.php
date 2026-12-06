<?php

namespace App\Events;

use Phpn\Broadcasting\Dispatchable;
use Phpn\Broadcasting\PresenceChannel;
use Phpn\Broadcasting\ShouldBroadcast;

/** broadcastAs() and broadcastWith(): the event "chat.message" with {"text": ..., "from": ...} */
class MessageSent implements ShouldBroadcast
{
    use Dispatchable;

    public function __construct(public int $room, public string $text, public string $from)
    {
    }

    public function broadcastOn(): PresenceChannel
    {
        return new PresenceChannel("room.{$this->room}");
    }

    public function broadcastAs(): string
    {
        return 'chat.message';
    }

    public function broadcastWith(): array
    {
        return ['text' => $this->text, 'from' => $this->from];
    }
}
