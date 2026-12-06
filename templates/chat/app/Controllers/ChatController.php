<?php

namespace App\Controllers;

use App\Models\Message;
use App\Models\Room;
use Phpn\Collection;
use Phpn\Http\HttpError;
use Phpn\Http\Request;

/**
 * Rooms and messages. Every new message (sent over the WebSocket or POSTed) is stored and broadcast to all
 * clients of ws://host/chat as {"type": "message", "message": {...}}; a new room as {"type": "room", "room": {...}}.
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
        broadcast('/chat', ['type' => 'room', 'room' => $room->toArray()]);
        return $room;
    }

    // GET /api/rooms/{room}/messages?after=42 -> the newest 50 (only newer than "after")
    public function messages(Room $room, int $after = 0): Collection
    {
        return $room->recent(50, $after);
    }

    // POST /api/rooms/{room}/messages {"author": "Ann", "text": "Hi"} -> 201
    public function post(Room $room, Request $r): Message
    {
        return self::say($room, (string)$r->input('author', ''), (string)$r->input('text', ''));
    }

    /** store a message and send it to every connected client */
    public static function say(Room $room, string $author, string $text): Message
    {
        $message = $room->messages()->create(['author' => trim($author), 'text' => trim($text)]);
        broadcast('/chat', ['type' => 'message', 'message' => $message->toArray()]);
        return $message;
    }

    /**
     * A WebSocket frame from a client: {"type": "message", "room": 1, "author": "Ann", "text": "Hi"}.
     * Returns what the server did: the stored message, or an error (sent back to that client only).
     */
    public static function receive(string $frame): array
    {
        $data = json_decode($frame, true);
        if (!is_array($data) || ($data['type'] ?? '') !== 'message') {
            return ['type' => 'error', 'error' => 'expected {"type": "message", "room": id, "author": "...", "text": "..."}'];
        }
        $room = Room::find((int)($data['room'] ?? 0));
        if ($room === null) {
            return ['type' => 'error', 'error' => 'no such room'];
        }
        try {
            return ['type' => 'message', 'message' => self::say($room, (string)($data['author'] ?? ''), (string)($data['text'] ?? ''))->toArray()];
        } catch (HttpError $e) {
            return ['type' => 'error', 'error' => $e->getMessage(), 'errors' => $e->errors()];
        }
    }
}
