<?php

namespace App\Models;

use Phpn\Broadcasting\BroadcastsEvents;
use Phpn\Broadcasting\PrivateChannel;
use Phpn\Model;

/** model broadcasting: TaskCreated / TaskUpdated / TaskDeleted to the owner's channel and the model's own one */
class Task extends Model
{
    use BroadcastsEvents;

    const FILLABLE = ['user_id', 'title', 'done'];

    public int $user_id = 0;
    public string $title = '';
    public bool $done = false;

    public function broadcastOn(string $event): array
    {
        return $event === 'deleted' ? [new PrivateChannel("tasks.{$this->user_id}")] : [new PrivateChannel("tasks.{$this->user_id}"), $this];
    }
}
