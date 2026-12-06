<?php

namespace App\Controllers;

use App\Events\MessageSent;
use App\Events\RoomCreated;
use App\Models\Message;
use App\Models\Room;
use Phpn\Collection;
use Phpn\Http\HttpError;
use Phpn\Http\Request;

/**
 * Rooms and messages. Live updates go out as broadcast events (docs/server/broadcasting.md): a new message as
 * MessageSent on the presence channel "chat.{room}", a new room as RoomCreated on the public channel "rooms".
 */
class ChatController
{
    // GET /api/rooms
    public function rooms(): Collection
    {
        return Room::query()->orderBy('name')->get();
    }

    // POST /api/rooms {"name": "random"} -> 201
    public function createRoom(Request $r): Room
    {
        $name = trim((string)$r->input('name', ''));
        if (Room::where('name', $name)->exists()) {
            throw HttpError::validation(['name' => 'this room already exists']);
        }
        $room = Room::create(['name' => $name]);
        broadcast(new RoomCreated($room));
        return $room;
    }

    // GET /api/rooms/{room}/messages?after=42 -> the newest 50 (only newer than "after")
    public function messages(Room $room, int $after = 0): Collection
    {
        return $room->recent(50, $after);
    }

    // POST /api/rooms/{room}/messages {"author": "Ann", "text": "Hi"} -> 201
    // toOthers(): the sender (its X-Socket-ID header) adds the message from this response instead
    public function post(Room $room, Request $r): Message
    {
        $message = $room->messages()->create(['author' => trim((string)$r->input('author', '')), 'text' => trim((string)$r->input('text', ''))]);
        broadcast(new MessageSent($message))->toOthers();
        return $message;
    }
}
