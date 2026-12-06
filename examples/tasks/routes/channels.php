<?php
// Broadcasting: who may subscribe to a private channel (POST /broadcasting/auth, docs/server/broadcasting.md).
// "App.Models.User.{id}": a user's own tasks as they change (App\Events\TaskChanged).

use App\Models\User;
use Phpn\Broadcast;

Broadcast::channel('App.Models.User.{id}', fn (User $user, $id) => $user->id === (int)$id);
