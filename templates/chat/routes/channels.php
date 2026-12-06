<?php
// Broadcasting: who may join a channel (POST /broadcasting/auth). "chat.{room}" is a presence channel: everyone in
// the room sees who else is there. The chat has no accounts, so guests may join; their name comes from the client
// (EchoClient::connect(params: ['name' => ...]) in the app, auth.params in the web page). With user accounts, use
// fn (User $user, $room) => ['id' => $user->id, 'name' => $user->name] and drop guests: true.

use App\Models\Room;
use Phpn\Broadcast;

Broadcast::channel('chat.{room}', function ($user, $room) {
    if (Room::find((int)$room) === null) {
        return false;
    }
    $name = mb_substr(trim((string)Broadcast::input('name', '')), 0, 40);
    return ['name' => $name !== '' ? $name : 'guest'];
}, guests: true);
