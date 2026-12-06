<?php

namespace App\Stores;

use Phpn\EchoClient;
use Phpn\Net\FetchError;
use Phpn\Store;

/**
 * The chat app: rooms and messages over HTTP, live updates by broadcasting (EchoClient — the Pusher protocol over one
 * WebSocket): RoomCreated on the channel "rooms", MessageSent and who is online on the presence channel "chat.{room}".
 */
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
    /** @var list<string> names of the people in the open room (you too) */
    public array $online = [];
    public string $error = '';

    public function __construct()
    {
        $this->server = getenv('CHAT_SERVER') ?: $this->server;
        $this->name = getenv('CHAT_NAME') ?: 'guest' . random_int(100, 999);
        $this->connect();
    }

    /** load the rooms and (re)connect to the broadcasting server (it reconnects by itself after a disconnect) */
    public function connect(): void
    {
        // the name goes with each channel authorization: routes/channels.php puts it in the member info
        EchoClient::connect($this->server, params: ['name' => $this->name]);
        EchoClient::channel('rooms')->listen('RoomCreated', fn () => $this->loadRooms());
        if ($this->room > 0) {
            $this->join($this->room);
        }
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
        if ($this->room > 0 && $this->room !== $id) {
            EchoClient::leave("chat.{$this->room}");
        }
        $this->room = $id;
        $this->messages = [];
        $this->online = [];
        go("/room/$id");
        $this->join($id);
        http($this->server)->async()->get("/api/rooms/$id/messages")
            ->then(function (array $list) use ($id) {
                if ($this->room === $id) {
                    // messages that arrived live meanwhile stay
                    $this->messages = self::merge($list, $this->messages);
                }
            })
            ->catch(fn (FetchError $e) => toast($e->getMessage()));
    }

    /** the room's presence channel: who is online, and new messages */
    private function join(int $id): void
    {
        EchoClient::connection()->params['name'] = $this->name; // the name may have changed since connect()
        EchoClient::join("chat.$id")
            ->here(fn (array $users) => $this->online = self::names($users))
            ->joining(fn (array $user) => $this->online = self::names($this->members()))
            ->leaving(fn (array $user) => $this->online = self::names($this->members()))
            ->listen('MessageSent', fn (array $e) => $this->receive($e['message']));
    }

    /** the open room's members right now */
    private function members(): array
    {
        return array_values(EchoClient::connection()->channels["presence-chat.{$this->room}"]->members ?? []);
    }

    /** post over HTTP: the server broadcasts it to the others (toOthers — http() requests carry this app's socket id) */
    public function send(string $text): bool
    {
        $text = trim($text);
        if ($text === '' || $this->room === 0) {
            return false;
        }
        http($this->server)->async()->post("/api/rooms/{$this->room}/messages", ['author' => $this->name, 'text' => $text])
            ->then(fn (array $message) => $this->receive($message))
            ->catch(fn (FetchError $e) => toast($e->fields()['text'] ?? $e->getMessage()));
        return true;
    }

    /** a message from the server (live, or the reply to our own post) */
    public function receive(array $message): void
    {
        if ($message['room_id'] === $this->room) {
            $this->messages = self::merge($this->messages, [$message]);
        }
        $this->notify();
    }

    public function connected(): bool
    {
        return EchoClient::connected();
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

    /** member infos -> sorted names */
    public static function names(array $users): array
    {
        $names = [];
        foreach ($users as $u) {
            $names[] = (string)($u['name'] ?? '?');
        }
        sort($names);
        return $names;
    }
}
