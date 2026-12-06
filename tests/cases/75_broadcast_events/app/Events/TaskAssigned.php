<?php

namespace App\Events;

use App\Models\Task;
use Phpn\Broadcasting\Channel;
use Phpn\Broadcasting\Dispatchable;
use Phpn\Broadcasting\InteractsWithSockets;
use Phpn\Broadcasting\PrivateChannel;
use Phpn\Broadcasting\ShouldBroadcast;

/** a model in a public property is sent as its array; broadcastWhen() can skip the broadcast */
class TaskAssigned implements ShouldBroadcast
{
    use Dispatchable, InteractsWithSockets;

    private string $secret = 'not sent';

    public function __construct(public Task $task, public string $by = '')
    {
    }

    public function broadcastOn(): array
    {
        return [new PrivateChannel("tasks.{$this->task->user_id}"), new Channel('activity'), 'activity'];
    }

    public function broadcastWhen(): bool
    {
        return $this->task->title !== 'quiet';
    }
}
