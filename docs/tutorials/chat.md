# Tutorial: a real-time chat

A chat with rooms: messages are stored in SQLite, every new message is pushed to all connected clients over a
WebSocket, and a native app (desktop, Android, web) shows the rooms and the live conversation.

| Rooms | A room |
|---|---|
| ![Rooms](../screenshots/tutorial-chat-rooms.png) | ![A room](../screenshots/tutorial-chat-app.png) |

## 1. Create the project

```bash
phpn new mychat --template chat
cd mychat
phpn migrate --seed        # chat.db: #general, #random, #help
phpn run server.php        # http://localhost:8080 and ws://localhost:8080/chat
```

In two more terminals:

```bash
CHAT_NAME=Ann phpn run
CHAT_NAME=Bo phpn run
```

Open `#general` in both and type: each message appears in the other window at once.

## 2. Rooms and messages

Two tables (`database/migrations/…_create_chat_tables.php`) and two models. A room has many messages;
`recent()` returns the newest ones in the order a chat shows them:

```php
class Room extends Model
{
    const RULES = ['name' => 'required|string|min:2|max:40|regex:/^[\w -]+$/'];
    const FILLABLE = ['name'];

    public string $name = '';

    public function messages(): ModelQuery
    {
        return $this->hasMany(Message::class);
    }

    public function recent(int $n = 50, int $after = 0): Collection
    {
        $query = $this->messages()->latest()->limit($n);
        return ($after > 0 ? $query->where('id', '>', $after) : $query)->get()->reverse()->values();
    }
}
```

## 3. The server: HTTP for history, WebSocket for live messages

```php
// server.php
$server = new Server(port: 8080, db: 'chat.db');
$server->middleware(Cors::class);

$server->ws('/chat', function (WebSocket $ws, string $frame) {
    $result = ChatController::receive($frame);
    if ($result['type'] === 'error') {
        $ws->send(json_encode($result));        // only to the sender
    }
});
```

```php
// routes/api.php — every route here is under /api (Routing: ../server/routing.md)
Route::get('/rooms', [ChatController::class, 'rooms'])->name('rooms.index');
Route::post('/rooms', [ChatController::class, 'createRoom'])->name('rooms.store');
Route::get('/rooms/{room}/messages', [ChatController::class, 'messages'])->name('rooms.messages.index');
Route::post('/rooms/{room}/messages', [ChatController::class, 'post'])->name('rooms.messages.store');
```

Every path to a new message ends in `say()`: store it, then [`broadcast()`](../network/websocket.md#server-side)
it to every client connected to `/chat`:

```php
public static function say(Room $room, string $author, string $text): Message
{
    $message = $room->messages()->create(['author' => trim($author), 'text' => trim($text)]);
    broadcast('/chat', ['type' => 'message', 'message' => $message->toArray()]);
    return $message;
}
```

`receive()` turns a WebSocket frame — `{"type": "message", "room": 1, "author": "Ann", "text": "Hi"}` — into a
call to `say()`, and validation failures (`Message::RULES`) into an error for the sender. A message can also be
posted over HTTP, which is handy for bots and scripts:

```bash
curl -d '{"author": "bot", "text": "Deploy finished"}' localhost:8080/api/rooms/1/messages
```

!!! note
    `broadcast()` reaches the clients of its own process, so the server runs with one worker (the default).

## 4. The app: one WebSocket, many screens

`app/Stores/ChatStore.php` opens one connection with [`ws()`](../network/websocket.md#client) — it reconnects
by itself — and routes every event:

```php
public function connect(): void
{
    $this->ws?->close();
    $this->ws = ws(preg_replace('#^http#', 'ws', $this->server) . '/chat')->on(fn ($event) => $this->event($event));
    $this->loadRooms();
}

public function event(mixed $event): void
{
    $type = is_array($event) ? ($event['type'] ?? '') : '';
    if ($type === 'message' && $event['message']['room_id'] === $this->room) {
        $this->messages = self::merge($this->messages, [$event['message']]);
    } elseif ($type === 'room') {
        $this->loadRooms();
    }
    $this->notify();                            // redraw: the change came from the network, not a tap
}

public function send(string $text): bool
{
    $this->ws->send(['type' => 'message', 'room' => $this->room, 'author' => $this->name, 'text' => $text]);
    return true;
}
```

Opening a room loads its history over HTTP (`http()->async()`) and merges it with anything that arrived on the
socket meanwhile — `merge()` keys messages by id, so nothing shows twice.

The room page (`views/pages/Room.tpl`) puts the input under the app bar and the newest message right below it:

```smarty
{scaffold}
    {appbar title=("#" . $chat->roomName()) back}
    {row gap=8 pad=12}
        {input bind=$text hint="Message" grow enter=send}
        {button primary icon=check click=send}Send{/button}
    {/row}
    {body gap=8}
        {foreach $chat->newestFirst() as $m}
            {Bubble message=$m mine=($m['author'] === $chat->name)}
        {/foreach}
    {/body}
{/scaffold}
```

`views/components/Bubble.tpl` draws your own messages on the right in the primary color.

## 5. Tests

```bash
phpn test
```

`tests/ChatTest.php` calls the API in-process and feeds frames straight to the WebSocket handler:

```php
test('WebSocket frames: stored and answered, bad frames get an error', function () {
    $r = ChatController::receive(json_encode(['type' => 'message', 'room' => 1, 'author' => 'Bo', 'text' => 'over ws']));
    expect($r['message']['text'])->toBe('over ws');
    expect(ChatController::receive('not json')['type'])->toBe('error');
});
```

`tests/AppTest.php` starts the app headlessly and checks the store: the merge, and that a live event for another room
is ignored.

## 6. Build

```bash
phpn build server.php                                  # ./mychat-server
phpn build --target web main.php -o dist/index.html    # the app in a browser (WebSocket via the browser)
phpn apk main.php                                      # Android: set the server address on the rooms page
```

Ideas to continue: typing indicators (a `{"type": "typing"}` frame broadcast without storing it), unread counts per
room, or sign-in instead of a free-text name.
