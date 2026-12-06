# WebSocket

## Client

```php
$ws = ws('ws://192.168.1.5:8080/live')
    ->onOpen(fn () => toast('Connected'))
    ->on(function ($message) {     // an array for JSON, otherwise a string
        toast($message['title']);
        $this->notify();
    });
$ws->send(['type' => 'hello']);    // array → JSON; queued while not connected
$ws->close();
```

| Property / method | Meaning |
|---|---|
| `connected` | whether connected |
| `error` | last error message |
| `retry` | reconnect interval in seconds (default 2; `0` disables) |
| `ws($url, json: false)` | do not decode JSON automatically |
| `poll()`, `wait($sec)` | manual polling (for programs without UI) |

Non-blocking: in a UI app it is polled every frame. In a console/server program use `PhpnLoop::run()` (one pass) or `$ws->wait(1)`.
It reconnects automatically after a disconnect and answers pings with pongs.

## Server side

```php
// server.php
$server->ws('/live');
$server->post('/api/tasks', [TaskController::class, 'store']);
```

```php
// app/Controllers/TaskController.php
public function store(Request $r): array
{
    $d = $r->validate(title: 'required|max:200');
    $task = db()->tasks->create(title: $d['title']);
    broadcast('/live', ['type' => 'created', 'title' => $task['title']]);
    return $task;
}
```

`broadcast($path, $data)` sends to every client connected to that path (array → JSON) and returns the number of clients reached.
For events on channels (private, presence) across all workers, with Echo-style clients, see [Broadcasting](../server/broadcasting.md).

## Example: live sync

`examples/tasks`: when "Live updates" is enabled in Settings, `TaskStore::setLive()` connects to the server's `/live` channel;
when another device adds a task, a toast appears and the list is synced (`$sync->listen($ws)`: the server's
`changed` ping starts a [sync](sync.md) cycle).

![Live updates](../screenshots/live.png)

!!! note
    `ws://` only on the desktop, Android and Windows: `wss://` is not supported there yet.

## In the browser (`--target web`)

`ws()` uses the browser's [`WebSocket`](https://developer.mozilla.org/en-US/docs/Web/API/WebSocket), so `wss://`
works too. The API is the same: `on()`, `onOpen()`, `send()` (queued until connected), `close()`, `connected`,
`error`, automatic reconnection (`retry`). The browser answers pings itself. In a UI app the socket is polled every
frame; in a console program use `$ws->wait($sec)` (it yields to the browser so messages can arrive) — a busy loop
around `PhpnLoop::run()` never gives the browser a chance to deliver them. A page served over `https://` can only
open `wss://` connections. WebSocket connections are not subject to CORS, but the server sees the page's `Origin`
header and may check it.
