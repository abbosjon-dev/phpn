# Broadcasting (real-time events)

Broadcasting pushes server-side events to browsers and apps as they happen: a new chat message, an order that
shipped, who is online in a room. It works like Laravel's: an event class says **which channels** it goes to,
`routes/channels.php` says **who may listen** to private and presence channels, and clients subscribe with an
Echo-style API.

The phpn server is its own broadcaster. It speaks the **Pusher protocol (version 7)** on `ws://host/app/{key}`, so
[pusher-js](https://github.com/pusher/pusher-js) and [Laravel Echo](https://github.com/laravel/echo) connect to it
unchanged. You need no Pusher account, Reverb, Redis or Node process. With several worker processes, every worker sees
every event (see [Several workers](#several-workers)).

```php
// app/Events/OrderShipped.php
namespace App\Events;

use App\Models\Order;
use Phpn\Broadcasting\{Dispatchable, InteractsWithSockets, PrivateChannel, ShouldBroadcast};

class OrderShipped implements ShouldBroadcast
{
    use Dispatchable, InteractsWithSockets;

    public function __construct(public Order $order) {}

    public function broadcastOn(): array
    {
        return [new PrivateChannel("orders.{$this->order->id}")];
    }
}
```

```php
// routes/channels.php — who may subscribe (POST /broadcasting/auth)
use App\Models\{Order, User};
use Phpn\Broadcast;

Broadcast::channel('orders.{id}', fn (User $user, $id) => Order::find((int)$id)?->user_id === $user->id);
Broadcast::channel('chat.{room}', fn (User $user, $room) => ['id' => $user->id, 'name' => $user->name]); // presence
```

```php
// a controller
public function ship(Order $order): Order
{
    $order->update(['status' => 'shipped']);
    broadcast(new OrderShipped($order))->toOthers();   // or OrderShipped::dispatch($order) / event(new OrderShipped($order))
    return $order;
}
```

```html
<!-- a web page served by the same server -->
<script src="/broadcasting/echo.js"></script>
<script>
  const echo = new Echo();
  echo.private('orders.7').listen('OrderShipped', (e) => console.log(e.order.status));
</script>
```

When the project has a `routes/channels.php`, the server loads it and adds the broadcasting routes on its own. You
don't need to add anything to `server.php`.

| Route | What |
|---|---|
| `ws://host/app/{key}` | the WebSocket endpoint (Pusher protocol 7); `{key}` is `BROADCAST_KEY`, by default `phpn` |
| `POST /broadcasting/auth` | signs subscriptions to private and presence channels |
| `GET /broadcasting/echo.js` | a small Echo-style client for web pages (about 300 lines of JavaScript, no dependencies) |

## Events

An event is a class that implements `Phpn\Broadcasting\ShouldBroadcast`:

| Method | What |
|---|---|
| `broadcastOn()` | **required**: a channel or a list of channels: `new Channel('news')`, `new PrivateChannel('orders.1')`, `new PresenceChannel('chat.1')`, a plain name (`'news'`, `'private-orders.1'`) or a model (its `broadcastChannel()`: `App.Models.Order.1`) |
| `broadcastAs()` | the event name clients listen for; by default the class name (`App\Events\OrderShipped`, matched by `listen('OrderShipped')`) |
| `broadcastWith()` | the payload; by default the event's public properties (models as their `toArray()`) |
| `broadcastWhen()` | `false` skips the broadcast |

| Trait | Adds |
|---|---|
| `Dispatchable` | `OrderShipped::dispatch(...$args)`, `dispatchIf($cond, ...)`, `OrderShipped::broadcast(...)` (returns the pending broadcast, for `->toOthers()`) |
| `InteractsWithSockets` | `$socket` (the sender's socket id), `dontBroadcastToCurrentUser()`, `broadcastToEveryone()` |

The ways to send an event:

```php
broadcast(new OrderShipped($order));                 // to every subscriber
broadcast(new OrderShipped($order))->toOthers();     // not to the client that made this request (its X-Socket-ID header)
OrderShipped::dispatch($order);                      // Event::dispatch(): listeners, then broadcast
event(new OrderShipped($order));                     // the same

// no event class: an anonymous event
Broadcast::on('orders.1')->as('OrderUpdated')->with(['status' => 'shipped'])->toOthers()->send();
Broadcast::on(new PresenceChannel('chat.1'))->as('Typing')->send();
```

`broadcast()` sends the event **after the request** (or the queue job, WebSocket callback or timer) that queued it, so
`->toOthers()` can still be chained. The events of one request go out in the order they were queued.
`Broadcast::send($channels, $event, $data)` sends one at once.

!!! note "`broadcast('/path', $data)`"
    The older helper `broadcast('/live', $data)`, which sends a raw frame to the clients of one `ws()` route, keeps
    working. When its first argument is an object, `broadcast()` broadcasts an event.

### toOthers and X-Socket-ID

Each WebSocket connection gets a socket id (`"pid.n"`). A client sends it in the `X-Socket-ID` header with its HTTP
requests, and `toOthers()` skips that connection. The sender usually adds its own message from the HTTP response, so it
doesn't get the message twice. All the built-in clients send the header for you: `echo.js` (for `fetch()` to the same
site), `EchoClient` (for `http()` to the server), and Laravel Echo (axios). The `Cors` middleware allows the header.

### Plain events and listeners

`Phpn\Event` is a small event dispatcher. It works with any object, whether or not it broadcasts:

```php
use Phpn\Event;

Event::listen(OrderShipped::class, fn (OrderShipped $e) => mail_customer($e->order));
Event::dispatch(new OrderShipped($order));   // listeners (by class or interface), then broadcast if ShouldBroadcast
```

## Model broadcasting

A model with the `BroadcastsEvents` trait broadcasts its own changes: `created`, `updated`, `deleted`, `trashed` (soft
deletes) and `restored`. Each goes out as `{Model}{Event}` (`TaskCreated`, `TaskUpdated`, …) with
`['model' => $task->toArray()]`, to everyone except the client that made the request.

```php
use Phpn\Broadcasting\{BroadcastsEvents, PrivateChannel};

class Task extends Model
{
    use BroadcastsEvents;

    // optional: the default is the model's own private channel, "private-App.Models.Task.{id}"
    public function broadcastOn(string $event): array
    {
        return [new PrivateChannel("tasks.{$this->user_id}")];
    }
}
```

```js
echo.private('tasks.1').listen('TaskCreated', (e) => add(e.model)).listen('TaskDeleted', (e) => remove(e.model.id));
```

## Channels and authorization

| Kind | Name on the wire | Who may subscribe |
|---|---|---|
| public | `news` | anyone |
| private | `private-orders.1` | whoever `routes/channels.php` allows |
| presence | `presence-chat.1` | the same, and members see each other: `here` / `joining` / `leaving` |

`Broadcast::channel($pattern, $callback, guests: false)` registers who may subscribe. The pattern doesn't include the
`private-`/`presence-` prefix. `{params}` are passed to the callback after the user, in order:

- For a **private** channel, return `true` to allow the subscription.
- For a **presence** channel, return the member's info (an array, shared with the other members). Its `user_id` is
  the user's id.
- Return `false` (or `null`) to deny the subscription (`403`).
- Without `guests: true`, the callback runs only for signed-in users. A guest gets a `403`.

The signed-in user is found as on any route (session cookie or bearer token, see [Authentication](auth.md)).
`Broadcast::routes(middleware: ['auth:sanctum'])` adds middleware to the auth route, and `prefix:` moves it.

```php
// guests in a presence channel: without an 'id' in the info, the member id is the socket id
Broadcast::channel('lobby', fn (?User $user) => ['name' => $user?->name ?? Broadcast::input('name', 'guest')], guests: true);
```

`Broadcast::input('name')` reads a field the client sent along with the auth request. This is `auth.params` in Echo
and `params:` in `EchoClient::connect()`.

When the request is signed in by the session cookie (no `Authorization` header), it must also carry the page's CSRF
token. `echo.js` sends it from `<meta name="csrf-token">`, and so does Laravel Echo.

Each connection may whisper **client events** (`client-typing`, …) on the private and presence channels it has
joined. They go to the other subscribers and aren't sent to the server app.

## Clients

### Web pages: /broadcasting/echo.js

```html
<script src="/broadcasting/echo.js"></script>
<script>
  const echo = new Echo({ auth: { params: { name: 'Ann' } } });   // ws(s)://this host/app/{key}
  echo.onState((s) => console.log(s));                             // 'connected', 'connecting', 'unavailable'

  echo.channel('news').listen('.breaking', (e) => …);              // a leading '.': the name as sent (broadcastAs)
  echo.private('orders.7').listen('OrderShipped', (e) => …);
  echo.join('chat.1')
    .here((users) => …).joining((user) => …).leaving((user) => …)
    .listen('MessageSent', (e) => …)
    .listenForWhisper('typing', (e) => …);
  echo.join('chat.1').whisper('typing', { name: 'Ann' });
  echo.leave('chat.1');
</script>
```

The options are `key`, `wsHost`, `wsPort`, `forceTLS`, `authEndpoint`, `auth: {headers, params}`,
`namespace` (`'App.Events'`) and `interceptFetch` (default `true`: it adds `X-Socket-ID` to `fetch()`). The client
reconnects by itself and subscribes to its channels again.

### pusher-js and Laravel Echo

```js
import Echo from 'laravel-echo';
import Pusher from 'pusher-js';

window.Echo = new Echo({
  broadcaster: 'pusher', client: new Pusher('phpn', {
    wsHost: location.hostname, wsPort: 8080, wssPort: 443, forceTLS: false, enabledTransports: ['ws', 'wss'],
    cluster: '', authEndpoint: '/broadcasting/auth',
  }),
});
```

`tests/broadcast_pusher.mjs` checks this setup against pusher-js 8 and laravel-echo 1: channel auth (allowed and
refused), `toOthers`, presence, whispers and `broadcastAs`.

### phpn apps: EchoClient

`Phpn\EchoClient` is the same API for a native phpn app (desktop, mobile, web). Callbacks run on the UI thread, so
they can update a [store](../ui/state.md) directly. (The class isn't called `Echo` because `echo` is a PHP keyword.)

```php
use Phpn\EchoClient;

EchoClient::connect('https://api.example.com', token: $token);     // key: 'phpn', authEndpoint: '/broadcasting/auth'
EchoClient::private("orders.{$id}")->listen('OrderShipped', fn (array $e) => $this->status = $e['order']['status']);
EchoClient::join('chat.1')
    ->here(fn (array $users) => $this->online = $users)
    ->joining(fn (array $user) => $this->online[] = $user)
    ->leaving(fn (array $user) => $this->online = array_values(array_filter($this->online, fn ($u) => $u !== $user)))
    ->listen('MessageSent', fn (array $e) => $this->messages[] = $e['message']);
EchoClient::join('chat.1')->whisper('typing', ['name' => 'Ann']);
EchoClient::leave('chat.1');
EchoClient::connected();       // bool
EchoClient::token($newToken);  // after signing in: the auth requests use it
```

`connect()` also takes `key:`, `headers:`, `params:` (sent with every channel authorization), `authEndpoint:` and
`namespace:`. After a disconnect it reconnects by itself and subscribes to its channels again. Its socket id goes with
`http($url)` requests to the same server, so `toOthers()` works.

## Several workers

`new Server(workers: 4)` (or `PHPN_WORKERS=4`) forks worker processes, and a WebSocket client is connected to just one
of them. The workers share their events through a local **hub** with no extra service:

- Each worker binds a unix datagram socket in one directory (`$TMPDIR/phpn-broadcast-{port}`, or set
  `PHPN_BROADCAST_DIR`).
- An event is sent to every socket there. Each worker delivers it to its own subscribers, and `toOthers()` holds
  everywhere.
- Presence members are kept on every worker, so `here` lists everyone in the channel, wherever they connected.
- When a worker exits or crashes, its socket refuses the next send. The others then remove its socket and its
  presence members (`leaving` fires), and a restarted worker asks the others for the current members.

Queue workers and console commands on the same machine broadcast through the hub as well. They find it by `PORT`
(default 8080) or `PHPN_BROADCAST_DIR`.
Several **machines** behind a load balancer need a shared broadcaster. Point the clients at one broadcasting server
and send events to it, for example with a small authenticated route that calls `Broadcast::send()`.

## Testing

```php
use Phpn\Broadcast;

test('shipping broadcasts to the order channel', function () {
    Broadcast::fake();
    post('/orders/7/ship', [], ['X-Socket-ID' => '1.1']);
    $sent = Broadcast::broadcasted('OrderShipped');
    expect($sent)->toHaveCount(1);
    expect($sent[0]['channels'])->toBe(['private-orders.7']);
    expect($sent[0]['except'])->toBe('1.1');
});

test('only the owner may listen', function () {
    actingAs(User::find(2));
    expect(post('/broadcasting/auth', ['socket_id' => '1.1', 'channel_name' => 'private-orders.7']))->toHaveStatus(403);
});
```

`Broadcast::fake()` records the events instead of sending them. Each entry in `broadcasted()` has `event`, `channels`,
`data` and `except`. `Event::fake()` and `Event::dispatched()` do the same for `Event::dispatch()`.
`Broadcast::members('chat.1')` lists the members of a presence channel, and `Broadcast::connections()` counts this
worker's WebSocket clients.

## Configuration

| Variable | What |
|---|---|
| `BROADCAST_KEY` (`PUSHER_APP_KEY`, `REVERB_APP_KEY`) | the app key in `ws://host/app/{key}`; default `phpn` |
| `BROADCAST_SECRET` (`PUSHER_APP_SECRET`, `REVERB_APP_SECRET`) | signs channel authorizations; by default derived from `APP_KEY` |
| `PHPN_BROADCAST_DIR` | the hub's directory (shared by the workers, and by queue workers on the same machine) |
| `PHPN_BROADCAST_DEBUG=1` | logs the protocol and the hub to stderr |

The server tells clients to ping after 30 seconds of silence (`activity_timeout`), as pusher-js expects. A presence
member leaves when its connection closes.

Windows servers run a single process, so they have no hub. The web target has no server.

See also: the [chat template](../cli.md) (`phpn new mychat --template chat`), [WebSocket](../network/websocket.md) for
raw WebSocket routes, and [Background jobs](queue-jobs.md).
