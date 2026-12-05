<?php

namespace App\Stores;

use Phpn\Net\FetchError;
use Phpn\Net\Ws;
use Phpn\Store;

/** The chat app: rooms over HTTP, messages live over one WebSocket (ws://server/chat) */
class ChatStore extends Store
{
    /** the chat server; CHAT_SERVER overrides it */
    public string $server = 'http://127.0.0.1:8080';
    public string $name = '';
    /** @var list<array> id, name */
    public array $rooms = [];
    public int $room = 0;
    /** @var list<array> messages of the open room, oldest first: id, room_id, author, text, created_at */
    public array $messages = [];
    public string $error = '';
    private ?Ws $ws = null;

    public function __construct()
    {
        $this->server = getenv('CHAT_SERVER') ?: $this->server;
        $this->name = getenv('CHAT_NAME') ?: 'guest' . random_int(100, 999);
        $this->connect();
    }

    /** load the rooms and open the WebSocket (it reconnects by itself after a disconnect) */
    public function connect(): void
    {
        $this->ws?->close();
        $this->ws = ws(preg_replace('#^http#', 'ws', $this->server) . '/chat')->on(fn ($event) => $this->event($event));
        $this->loadRooms();
    }

    public function loadRooms(): void
    {
        http($this->server)->async()->get('/api/rooms')
            ->then(function (array $rooms) {
                $this->rooms = $rooms;
                $this->error = '';
            })
            ->catch(fn (FetchError $e) => $this->error = $e->offline() ? 'Cannot reach the chat server. Start it with: phpn run server.php' : $e->getMessage());
    }

    public function createRoom(string $name): void
    {
        http($this->server)->async()->post('/api/rooms', ['name' => $name])
            ->then(fn ($room) => $this->open($room['id']))
            ->catch(fn (FetchError $e) => toast($e->fields()['name'] ?? $e->getMessage()));
    }

    /** show a room: its last messages, then live ones */
    public function open(int $id): void
    {
        $this->room = $id;
        $this->messages = [];
        go("/room/$id");
        http($this->server)->async()->get("/api/rooms/$id/messages")
            ->then(function (array $list) use ($id) {
                if ($this->room === $id) {
                    // messages that arrived over the WebSocket meanwhile stay
                    $this->messages = self::merge($list, $this->messages);
                }
            })
            ->catch(fn (FetchError $e) => toast($e->getMessage()));
    }

    public function send(string $text): bool
    {
        $text = trim($text);
        if ($text === '' || $this->ws === null) {
            return false;
        }
        $this->ws->send(['type' => 'message', 'room' => $this->room, 'author' => $this->name, 'text' => $text]);
        return true;
    }

    /** a WebSocket event from the server */
    public function event(mixed $event): void
    {
        $type = is_array($event) ? ($event['type'] ?? '') : '';
        if ($type === 'message' && $event['message']['room_id'] === $this->room) {
            $this->messages = self::merge($this->messages, [$event['message']]);
        } elseif ($type === 'room') {
            $this->loadRooms();
        } elseif ($type === 'error') {
            toast($event['error']);
        }
        $this->notify();
    }

    public function connected(): bool
    {
        return $this->ws?->connected ?? false;
    }

    public function roomName(): string
    {
        foreach ($this->rooms as $r) {
            if ($r['id'] === $this->room) {
                return $r['name'];
            }
        }
        return '';
    }

    /** newest first, as the room page lists them */
    public function newestFirst(): array
    {
        return array_reverse($this->messages);
    }

    /** two message lists by id, without duplicates, oldest first */
    public static function merge(array $a, array $b): array
    {
        $byId = [];
        foreach (array_merge($a, $b) as $m) {
            $byId[$m['id']] = $m;
        }
        ksort($byId);
        return array_values($byId);
    }
}
