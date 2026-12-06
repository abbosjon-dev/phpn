<?php

namespace App\Events;

use App\Models\Task;
use Phpn\Broadcasting\Channel;
use Phpn\Broadcasting\PrivateChannel;
use Phpn\Broadcasting\ShouldBroadcast;

/**
 * A task was created, changed or deleted (docs/server/broadcasting.md). It goes to the owner's private channel
 * "App.Models.User.{id}" (routes/channels.php), and a guest's task to the public channel "tasks". A web page listens
 * with new Echo().private('App.Models.User.1').listen('TaskChanged', e => ...) (/broadcasting/echo.js), an app with
 * EchoClient, and pusher-js / Laravel Echo work too.
 */
class TaskChanged implements ShouldBroadcast
{
    public function __construct(public Task $task, public string $action)
    {
    }

    public function broadcastOn(): Channel
    {
        return $this->task->user_id !== null ? new PrivateChannel("App.Models.User.{$this->task->user_id}") : new Channel('tasks');
    }

    public function broadcastWith(): array
    {
        return ['action' => $this->action, 'task' => $this->action === 'deleted' ? ['id' => $this->task->id] : $this->task->toArray()];
    }
}
