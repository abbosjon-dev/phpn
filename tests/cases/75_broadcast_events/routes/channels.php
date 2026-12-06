<?php

use App\Models\Task;
use App\Models\User;
use Phpn\Broadcast;

Broadcast::channel('tasks.{userId}', fn (User $user, $userId) => (int)$userId === $user->id);
Broadcast::channel('App.Models.Task.{id}', fn (User $user, $id) => Task::find((int)$id)?->user_id === $user->id);
Broadcast::channel('team.{team}', fn (User $user, string $team) => $team === 'red' ? ['id' => $user->id, 'name' => $user->name] : false);
