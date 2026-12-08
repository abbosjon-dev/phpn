<?php
// phpn real-time broadcasting (docs/server/broadcasting.md), in the style of Laravel's:
//
//   class OrderShipped implements ShouldBroadcast                       // app/Events/OrderShipped.php
//   {
//       use Dispatchable, InteractsWithSockets;
//       public function __construct(public Order $order) {}
//       public function broadcastOn(): array { return [new PrivateChannel("orders.{$this->order->id}")]; }
//   }
//
//   broadcast(new OrderShipped($order))->toOthers();                   // or OrderShipped::dispatch($order), event(...)
//   Broadcast::on('orders.1')->as('OrderUpdated')->with(['status' => 'shipped'])->send();
//
//   // routes/channels.php — who may subscribe to private and presence channels (POST /broadcasting/auth)
//   Broadcast::channel('orders.{id}', fn (User $user, int $id) => Order::find($id)?->user_id === $user->id);
//   Broadcast::channel('chat.{room}', fn (User $user, int $room) => ['id' => $user->id, 'name' => $user->name]);
//
// The server speaks the Pusher protocol on ws://host/app/{key}: pusher-js / Laravel Echo connect to it, and so do the
// built-in clients — /broadcasting/echo.js for web pages and Phpn\EchoClient for apps. With several worker processes
// every worker binds a unix datagram socket in one directory (Hub): an event is sent to each of them, presence
// members are replicated, a worker that is gone is noticed by the failed send.

namespace Phpn\Broadcasting;

use Phpn\Broadcast;
use Phpn\Http\Request;
use Phpn\Http\WebSocket;
use Phpn\Model;

/** an event sent to WebSocket clients: broadcastOn() names the channels (optional: broadcastAs(), broadcastWith(), broadcastWhen()) */
interface ShouldBroadcast
{
    /** @return Channel|string|array<Channel|string|Model> */
    public function broadcastOn();
}

/** sent at once (phpn sends every broadcast event right after the request / job that raised it, so both are the same) */
interface ShouldBroadcastNow extends ShouldBroadcast
{
}

/** a public channel: anyone may subscribe */
class Channel implements \Stringable
{
    public function __construct(public string $name)
    {
    }

    public function __toString(): string
    {
        return $this->name;
    }
}

/** a private channel ("private-" + name): routes/channels.php decides who may subscribe */
class PrivateChannel extends Channel
{
    public function __construct(string $name)
    {
        parent::__construct(str_starts_with($name, 'private-') ? $name : "private-$name");
    }
}

/** a presence channel ("presence-" + name): like a private one, and every member knows who else is there */
class PresenceChannel extends Channel
{
    public function __construct(string $name)
    {
        parent::__construct(str_starts_with($name, 'presence-') ? $name : "presence-$name");
    }
}

/** Event::dispatch(...$args) — new static(...$args), sent to the listeners (and broadcast when it is a ShouldBroadcast) */
trait Dispatchable
{
    public static function dispatch(mixed ...$args): void
    {
        \Phpn\Event::dispatch(new static(...$args));
    }

    /** dispatch only when $condition is true */
    public static function dispatchIf(bool $condition, mixed ...$args): void
    {
        if ($condition) {
            \Phpn\Event::dispatch(new static(...$args));
        }
    }

    /** broadcast(new static(...$args)) — ->toOthers() works on the result */
    public static function broadcast(mixed ...$args): PendingBroadcast
    {
        return Broadcast::event(new static(...$args));
    }
}

/** ->dontBroadcastToCurrentUser(): the client that made the current request (its X-Socket-ID header) does not get the event */
trait InteractsWithSockets
{
    public ?string $socket = null;

    public function dontBroadcastToCurrentUser(): static
    {
        $this->socket = Broadcast::socket();
        return $this;
    }

    public function broadcastToEveryone(): static
    {
        $this->socket = null;
        return $this;
    }
}

/**
 * Model broadcasting: created / updated / deleted (and trashed / restored with soft deletes) are broadcast as
 * "{Model}{Event}" (TaskCreated, TaskUpdated ...) with {"model": {...}} to the channels broadcastOn($event) returns
 * (a model in that list means its private channel "App.Models.Task.5"). Not sent to the client that made the request.
 *   class Task extends Model { use BroadcastsEvents;
 *       public function broadcastOn(string $event): array { return [new PrivateChannel("tasks.{$this->user_id}")]; } }
 */
trait BroadcastsEvents
{
    /** @internal registers the model listeners (Model::bootIfNotBooted) */
    public static function bootBroadcastsEvents(): void
    {
        static::created(fn (Model $m) => $m->broadcastModelEvent('created'));
        static::updated(fn (Model $m) => $m->broadcastModelEvent('updated'));
        static::deleted(fn (Model $m) => $m->broadcastModelEvent(static::SOFT_DELETES ? 'trashed' : 'deleted'));
        static::restored(fn (Model $m) => $m->broadcastModelEvent('restored'));
    }

    /** broadcast one of this model's events now (also usable by hand: $task->broadcastModelEvent('updated')) */
    public function broadcastModelEvent(string $event): void
    {
        $channels = $this->broadcastOn($event);
        if (!$channels) {
            return;
        }
        $name = method_exists($this, 'broadcastAs') ? (string)$this->broadcastAs($event)
            : substr(static::class, (int)strrpos('\\' . static::class, '\\')) . ucfirst($event);
        $data = method_exists($this, 'broadcastWith') ? (array)$this->broadcastWith($event) : ['model' => $this->toArray()];
        $p = Broadcast::on($channels)->as($name)->with($data);
        $p->toOthers();
        $p->send();
    }

    /** the model's private channel name (without "private-"): App.Models.Task.5 */
    public function broadcastChannel(): string
    {
        return str_replace('\\', '.', static::class) . '.' . $this->id;
    }
}

/** broadcast(new X): sent after the current request / job / WebSocket callback; ->toOthers() leaves out the sender */
final class PendingBroadcast
{
    public bool $sent = false;

    public function __construct(public object $event, public ?string $except = null)
    {
    }

    /** not to the client that made the current request (its X-Socket-ID header) */
    public function toOthers(): static
    {
        $this->except = Broadcast::socket();
        if (property_exists($this->event, 'socket')) {
            $this->event->socket = $this->except;
        }
        return $this;
    }

    /** send now instead of after the request */
    public function send(): void
    {
        Broadcast::sendPending($this);
    }
}

/** Broadcast::on('orders.1')->as('OrderUpdated')->with([...])->send() — an event without a class */
final class AnonymousEvent
{
    public string $name = 'AnonymousEvent';
    public array $data = [];
    public ?string $except = null;

    /** @param list<Channel|string|Model> $channels */
    public function __construct(public array $channels)
    {
    }

    public function as(string $name): static
    {
        $this->name = $name;
        return $this;
    }

    public function with(mixed $data): static
    {
        $this->data = $data instanceof \JsonSerializable ? (array)$data->jsonSerialize() : (array)$data;
        return $this;
    }

    public function toOthers(): static
    {
        $this->except = Broadcast::socket();
        return $this;
    }

    public function send(): void
    {
        Broadcast::send($this->channels, $this->name, $this->data, $this->except);
    }
}

/**
 * The Pusher protocol (version 7) on this worker's WebSocket connections: pusher:subscribe / unsubscribe / ping,
 * client-* events (private and presence channels), pusher_internal:subscription_succeeded / member_added / member_removed.
 * @internal
 */
final class PusherServer
{
    /** @var array<string, WebSocket> socket id -> connection (this worker) */
    public static array $sockets = [];
    /** @var array<string, array<string, true>> channel -> socket ids subscribed here */
    public static array $subs = [];
    /** @var array<string, array<string, array{0: mixed, 1: mixed}>> presence channel -> socket id -> [user id, user info] (this worker) */
    public static array $local = [];
    /** @var array<string, array<string, array{id: mixed, info: mixed, nodes: array<int, true>}>> presence channel -> user -> every worker's view */
    public static array $members = [];
    /** pusher-js pings after this many idle seconds */
    public static int $activityTimeout = 30;
    /** whether clients may send client-* events (whispers) on the private and presence channels they joined */
    public static bool $clientEvents = true;
    public static ?\Phpn\Http\Server $server = null;
    /** PHPN_BROADCAST_DEBUG=1: every frame and hub message on STDERR */
    public static bool $debug = false;

    public static function start(\Phpn\Http\Server $s): void
    {
        self::$server = $s;
        self::$debug = (bool)getenv('PHPN_BROADCAST_DEBUG');
        if (Hub::start($s)) {
            $s->watch(Hub::$sock, fn () => self::receive());
            Hub::publish(['t' => 'hello', 'n' => Hub::$node]);
        }
        $s->every(5, fn () => self::tick());
    }

    public static function stop(): void
    {
        foreach (array_keys(self::$sockets) as $sid) {
            self::forget($sid);
        }
        Hub::publish(['t' => 'bye', 'n' => Hub::$node]);
        Hub::stop();
    }

    /** a new connection: its socket id */
    public static function open(WebSocket $ws): void
    {
        $sid = getmypid() . '.' . $ws->id;
        $ws->data['socket_id'] = $sid;
        self::$sockets[$sid] = $ws;
        self::frame($ws, 'pusher:connection_established', null, json_encode(['socket_id' => $sid, 'activity_timeout' => self::$activityTimeout]));
    }

    public static function close(WebSocket $ws): void
    {
        $sid = (string)($ws->data['socket_id'] ?? '');
        if ($sid !== '') {
            self::forget($sid);
        }
    }

    /** a frame from a client */
    public static function message(WebSocket $ws, string $raw): void
    {
        $sid = (string)($ws->data['socket_id'] ?? '');
        if (self::$debug) {
            fwrite(STDERR, "[broadcast " . getmypid() . "] <- $sid $raw\n");
        }
        $m = json_decode($raw, true);
        if (!is_array($m) || !is_string($m['event'] ?? null)) {
            self::error($ws, 4200, 'Invalid message format');
            return;
        }
        $event = $m['event'];
        $data = $m['data'] ?? [];
        if (is_string($data) && str_starts_with(ltrim($data), '{')) {
            $data = json_decode($data, true) ?? $data;
        }
        if ($event === 'pusher:ping') {
            self::frame($ws, 'pusher:pong', null, '{}');
        } elseif ($event === 'pusher:subscribe' && is_array($data)) {
            self::subscribe($ws, $sid, (string)($data['channel'] ?? ''), (string)($data['auth'] ?? ''), $data['channel_data'] ?? null);
        } elseif ($event === 'pusher:unsubscribe' && is_array($data)) {
            self::unsubscribe($sid, (string)($data['channel'] ?? ''));
        } elseif (str_starts_with($event, 'client-')) {
            $ch = (string)($m['channel'] ?? '');
            if (!self::$clientEvents || !isset(self::$subs[$ch][$sid]) || !(str_starts_with($ch, 'private-') || str_starts_with($ch, 'presence-'))) {
                self::error($ws, 4301, 'Client event rejected: subscribe to a private or presence channel first');
                return;
            }
            $out = ['event' => $event, 'channel' => $ch, 'data' => $m['data'] ?? null];
            if (isset(self::$local[$ch][$sid])) {
                $out['user_id'] = self::$local[$ch][$sid][0];
            }
            $frame = json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            self::deliverFrame($ch, $frame, $sid);
            Hub::publish(['t' => 'raw', 'ch' => $ch, 'f' => $frame, 'x' => $sid]);
        }
    }

    private static function subscribe(WebSocket $ws, string $sid, string $ch, string $auth, mixed $channelData): void
    {
        if ($ch === '' || strlen($ch) > 200 || !preg_match('/^[A-Za-z0-9_\-=@,.;]+$/', $ch)) {
            self::error($ws, 4009, 'Invalid channel name', $ch);
            return;
        }
        $presence = str_starts_with($ch, 'presence-');
        if ($presence || str_starts_with($ch, 'private-')) {
            $cd = is_string($channelData) ? $channelData : null;
            if (!hash_equals(Broadcast::signature($sid, $ch, $presence ? (string)$cd : null), $auth)) {
                self::error($ws, 4009, 'Connection is unauthorized', $ch);
                return;
            }
        }
        if (isset(self::$subs[$ch][$sid])) {
            self::unsubscribe($sid, $ch); // subscribing again: fresh member data
        }
        self::$subs[$ch][$sid] = true;
        if (!$presence) {
            self::frame($ws, 'pusher_internal:subscription_succeeded', $ch, '{}');
            return;
        }
        $member = json_decode((string)$channelData, true);
        $uid = is_array($member) ? ($member['user_id'] ?? $sid) : $sid;
        $info = is_array($member) ? ($member['user_info'] ?? null) : null;
        $first = !self::hasLocalUser($ch, $uid);
        self::$local[$ch][$sid] = [$uid, $info];
        if ($first) {
            self::addMember($ch, $uid, $info, Hub::$node, $sid);
        }
        // the other workers hear of the member before the client does: whatever the client (or someone it tells)
        // does next reaches a worker that already has the datagram queued (unsubscribe() reads it first)
        if ($first) {
            Hub::publish(['t' => 'join', 'n' => Hub::$node, 'ch' => $ch, 'u' => $uid, 'i' => $info]);
        }
        $ids = [];
        $hash = [];
        foreach (self::$members[$ch] ?? [] as $k => $m) {
            $ids[] = $m['id'];
            $hash[(string)$k] = $m['info'];
        }
        self::frame($ws, 'pusher_internal:subscription_succeeded', $ch,
            json_encode(['presence' => ['ids' => $ids, 'hash' => (object)$hash, 'count' => count($ids)]], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    private static function unsubscribe(string $sid, string $ch): void
    {
        if (!isset(self::$subs[$ch][$sid])) {
            return;
        }
        unset(self::$subs[$ch][$sid]);
        if (!self::$subs[$ch]) {
            unset(self::$subs[$ch]);
        }
        if (isset(self::$local[$ch][$sid])) {
            $uid = self::$local[$ch][$sid][0];
            unset(self::$local[$ch][$sid]);
            if (!self::$local[$ch]) {
                unset(self::$local[$ch]);
            }
            if (!self::hasLocalUser($ch, $uid)) {
                // the user's last socket here: first take in the joins other workers sent meanwhile (the same user in
                // another tab, on another worker), or member_removed would go out for a user who is still there
                self::receive();
                self::removeMember($ch, $uid, Hub::$node);
                Hub::publish(['t' => 'leave', 'n' => Hub::$node, 'ch' => $ch, 'u' => $uid]);
            }
        }
    }

    /** a closed connection: leaves every channel */
    private static function forget(string $sid): void
    {
        foreach (array_keys(self::$subs) as $ch) {
            if (isset(self::$subs[$ch][$sid])) {
                self::unsubscribe($sid, (string)$ch);
            }
        }
        unset(self::$sockets[$sid]);
    }

    private static function hasLocalUser(string $ch, mixed $uid): bool
    {
        foreach (self::$local[$ch] ?? [] as $m) {
            if ((string)$m[0] === (string)$uid) {
                return true;
            }
        }
        return false;
    }

    /** a worker has the member now; true (and member_added to the others here) when the user was not in the channel yet */
    private static function addMember(string $ch, mixed $uid, mixed $info, int $node, ?string $except = null): bool
    {
        $k = (string)$uid;
        $new = !isset(self::$members[$ch][$k]);
        if ($new) {
            self::$members[$ch][$k] = ['id' => $uid, 'info' => $info, 'nodes' => []];
        }
        self::$members[$ch][$k]['nodes'][$node] = true;
        if ($new) {
            self::deliverFrame($ch, self::encode('pusher_internal:member_added', $ch,
                json_encode(['user_id' => $uid, 'user_info' => $info], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)), $except);
        }
        return $new;
    }

    /** a worker no longer has the member; member_removed when no worker has it */
    private static function removeMember(string $ch, mixed $uid, int $node): void
    {
        $k = (string)$uid;
        if (!isset(self::$members[$ch][$k])) {
            return;
        }
        unset(self::$members[$ch][$k]['nodes'][$node]);
        if (self::$members[$ch][$k]['nodes']) {
            return;
        }
        unset(self::$members[$ch][$k]);
        if (!self::$members[$ch]) {
            unset(self::$members[$ch]);
        }
        self::deliverFrame($ch, self::encode('pusher_internal:member_removed', $ch, json_encode(['user_id' => $uid], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)));
    }

    /** a worker stopped (or died): its members leave */
    public static function nodeGone(int $node): void
    {
        foreach (self::$members as $ch => $users) {
            foreach ($users as $m) {
                if (isset($m['nodes'][$node])) {
                    self::removeMember((string)$ch, $m['id'], $node);
                }
            }
        }
    }

    /** sends an event to this worker's subscribers of the channels; returns how many got it */
    public static function deliver(array $channels, string $event, string $data, ?string $except = null): int
    {
        $n = 0;
        foreach ($channels as $ch) {
            $n += self::deliverFrame((string)$ch, self::encode($event, (string)$ch, $data), $except);
        }
        return $n;
    }

    private static function deliverFrame(string $ch, string $frame, ?string $except = null): int
    {
        if (self::$debug) {
            fwrite(STDERR, "[broadcast " . getmypid() . "] -> $ch (" . count(self::$subs[$ch] ?? []) . " here, except $except) $frame\n");
        }
        $n = 0;
        foreach (self::$subs[$ch] ?? [] as $sid => $_) {
            $ws = self::$sockets[$sid] ?? null;
            if ($sid !== $except && $ws !== null && $ws->send($frame)) {
                $n++;
            }
        }
        return $n;
    }

    /** messages from other workers (or processes like queue:work) */
    public static function receive(): void
    {
        for ($i = 0; $i < 256; $i++) {
            $raw = Hub::$sock !== null ? __udg_recv(Hub::$sock) : false;
            if ($raw === false) {
                return;
            }
            $m = json_decode($raw, true);
            if (is_array($m)) {
                self::peer($m);
            }
        }
    }

    /** @internal one hub message */
    public static function peer(array $m): void
    {
        if (self::$debug) {
            fwrite(STDERR, "[broadcast " . getmypid() . "] hub " . json_encode($m) . "\n");
        }
        $node = (int)($m['n'] ?? 0);
        switch ($m['t'] ?? '') {
            case 'ev':
                self::deliver((array)$m['ch'], (string)$m['e'], (string)$m['d'], isset($m['x']) ? (string)$m['x'] : null);
                break;
            case 'raw':
                self::deliverFrame((string)$m['ch'], (string)$m['f'], isset($m['x']) ? (string)$m['x'] : null);
                break;
            case 'join':
                self::addMember((string)$m['ch'], $m['u'], $m['i'] ?? null, $node);
                break;
            case 'leave':
                self::removeMember((string)$m['ch'], $m['u'], $node);
                break;
            case 'hello':
                self::nodeGone($node); // a fresh worker: nothing of an earlier process with this id is left
                $mine = [];
                foreach (self::$local as $ch => $socks) {
                    foreach ($socks as [$uid, $info]) {
                        $mine[(string)$ch][(string)$uid] = [$uid, $info];
                    }
                }
                Hub::sendTo($node, ['t' => 'state', 'n' => Hub::$node, 'm' => $mine]);
                break;
            case 'state':
                foreach ((array)($m['m'] ?? []) as $ch => $users) {
                    foreach ((array)$users as [$uid, $info]) {
                        self::addMember((string)$ch, $uid, $info, $node);
                    }
                }
                break;
            case 'bye':
                self::nodeGone($node);
                break;
        }
    }

    /** every few seconds: workers that are gone without a word (killed) are noticed */
    public static function tick(): void
    {
        $known = [];
        foreach (self::$members as $users) {
            foreach ($users as $m) {
                foreach ($m['nodes'] as $n => $_) {
                    if ($n !== Hub::$node) {
                        $known[$n] = true;
                    }
                }
            }
        }
        foreach (array_keys($known) as $n) {
            if (!Hub::sendTo((int)$n, ['t' => 'ping', 'n' => Hub::$node])) {
                self::nodeGone((int)$n);
            }
        }
    }

    public static function encode(string $event, ?string $channel, string $data): string
    {
        $m = ['event' => $event];
        if ($channel !== null) {
            $m['channel'] = $channel;
        }
        $m['data'] = $data;
        return json_encode($m, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    private static function frame(WebSocket $ws, string $event, ?string $channel, string $data): void
    {
        $ws->send(self::encode($event, $channel, $data));
    }

    private static function error(WebSocket $ws, int $code, string $message, ?string $channel = null): void
    {
        $m = ['event' => 'pusher:error', 'data' => ['code' => $code, 'message' => $message]];
        if ($channel !== null) {
            $m['channel'] = $channel;
        }
        $ws->send(json_encode($m, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }
}

/**
 * Fan-out between the processes of one server: each worker binds "<dir>/<pid>.sock" (a unix datagram socket); a
 * message for everyone is sent to every socket file of the directory. Other processes (phpn queue:work, a console
 * command) find the directory the same way and only send. dir: PHPN_BROADCAST_DIR, or <tmp>/phpn-broadcast-<port>.
 * @internal
 */
final class Hub
{
    public static string $dir = '';
    public static mixed $sock = null;
    /** this worker's id in the hub (its pid); 0 — not bound */
    public static int $node = 0;

    public static function dirFor(int $port): string
    {
        $d = (string)getenv('PHPN_BROADCAST_DIR');
        return $d !== '' ? rtrim($d, '/') : rtrim(sys_get_temp_dir(), '/') . "/phpn-broadcast-$port";
    }

    /** binds this worker's socket (false: not available — Windows, WebAssembly; one process needs none) */
    public static function start(\Phpn\Http\Server $s): bool
    {
        $port = $s->boundPort ?: (int)(getenv('PORT') ?: 8080);
        self::$dir = self::dirFor($port);
        if (!is_dir(self::$dir)) {
            @mkdir(self::$dir, 0700, true);
        }
        $sock = __udg_bind(self::$dir . '/' . getmypid() . '.sock');
        if ($sock === false && !is_dir(self::$dir)) { // removed meanwhile by a worker that stopped
            @mkdir(self::$dir, 0700, true);
            $sock = __udg_bind(self::$dir . '/' . getmypid() . '.sock');
        }
        if ($sock === false) {
            self::$dir = '';
            return false;
        }
        self::$sock = $sock;
        self::$node = getmypid();
        return true;
    }

    public static function stop(): void
    {
        if (self::$sock !== null) {
            @fclose(self::$sock);
            @unlink(self::$dir . '/' . self::$node . '.sock');
            @rmdir(self::$dir); // the last worker to stop removes the directory
        }
        self::$sock = null;
        self::$node = 0;
    }

    /** the directory to publish to: this worker's, or (another process) the running server's */
    private static function target(): string
    {
        if (self::$dir !== '') {
            return self::$dir;
        }
        if (\Phpn\Web\Site::$testing || getenv('PHPN_TEST') === '1') {
            return ''; // tests never reach a server that happens to run on this machine
        }
        $d = self::dirFor((int)(getenv('PORT') ?: 8080));
        return is_dir($d) ? $d : '';
    }

    /** to every other process of the server */
    public static function publish(array $msg): void
    {
        $dir = self::target();
        if ($dir === '') {
            return;
        }
        $data = json_encode($msg, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        foreach (glob("$dir/*.sock") ?: [] as $path) {
            $pid = (int)basename($path, '.sock');
            if ($pid === self::$node || $pid <= 0) {
                continue;
            }
            self::deliver($path, $pid, $data);
        }
    }

    /** to one worker; false — it is gone */
    public static function sendTo(int $pid, array $msg): bool
    {
        $dir = self::target();
        if ($dir === '' || $pid <= 0) {
            return false;
        }
        return self::deliver("$dir/$pid.sock", $pid, json_encode($msg, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    private static function deliver(string $path, int $pid, string $data): bool
    {
        $err = __udg_send($path, $data);
        if ($err === 0) {
            return true;
        }
        if (in_array($err, [2, 61, 111], true)) { // ENOENT, ECONNREFUSED (macOS, Linux): nobody listens there any more
            @unlink($path);
            if (self::$node !== 0) {
                PusherServer::nodeGone($pid);
            }
        } else {
            fwrite(STDERR, "phpn broadcast: cannot reach worker $pid (error $err" . ($err === 90 || $err === 40 ? ': message too long' : '') . ")\n");
        }
        return false;
    }
}

/** the browser client served at /broadcasting/echo.js (__PHPN_KEY__ is replaced by the app key) @internal */
final class EchoScript
{
    public static function source(): string
    {
        return <<<'JS'
/* phpn Echo: a small Laravel Echo-style client for the Pusher protocol, served by phpn at /broadcasting/echo.js.
 *   const echo = new Echo();                        // ws(s)://this-host/app/{key}; options below
 *   echo.private('orders.1').listen('OrderShipped', e => ...);
 *   echo.join('chat.1').here(users => ...).joining(user => ...).leaving(user => ...).listen('MessageSent', e => ...);
 * Options: key, wsHost, wsPort, forceTLS, authEndpoint ('/broadcasting/auth'), auth: {headers: {}, params: {}},
 * namespace ('App.Events'). fetch() requests to this site get an X-Socket-ID header, so broadcast(...)->toOthers() works. */
(function (g) {
  'use strict';
  var KEY = '__PHPN_KEY__';

  function Echo(o) {
    if (!(this instanceof Echo)) return new Echo(o);
    o = o || {};
    var loc = g.location || { protocol: 'http:', hostname: '127.0.0.1', port: '' };
    var tls = o.forceTLS != null ? !!o.forceTLS : loc.protocol === 'https:';
    var port = o.wsPort || loc.port || (tls ? 443 : 80);
    this.options = o;
    this.key = o.key || KEY;
    this.url = o.url || ((tls ? 'wss://' : 'ws://') + (o.wsHost || loc.hostname) + ':' + port + '/app/' + this.key +
      '?protocol=7&client=phpn-echo&version=1.0');
    this.authEndpoint = o.authEndpoint || '/broadcasting/auth';
    this.auth = o.auth || {};
    this.namespace = o.namespace === undefined ? 'App.Events' : o.namespace;
    this.channels = {};
    this.state = 'connecting';
    this.socket_id = null;
    this.stateListeners = [];
    this.retry = 0;
    this.connect();
    if (o.interceptFetch !== false && g.fetch && !g.fetch.__phpnEcho) this.interceptFetch();
  }

  Echo.prototype.connect = function () {
    var self = this;
    var ws;
    try { ws = new g.WebSocket(this.url); } catch (e) { return this.reconnect(); }
    this.ws = ws;
    ws.onmessage = function (m) { self.onMessage(m.data); };
    ws.onclose = function () {
      if (self.ws !== ws) return;
      self.socket_id = null;
      self.setState('unavailable');
      self.reconnect();
    };
    ws.onerror = function () {};
  };

  Echo.prototype.reconnect = function () {
    var self = this;
    if (this.closed) return;
    clearTimeout(this.pinger);
    var wait = Math.min(10000, 500 * Math.pow(2, this.retry++));
    setTimeout(function () { if (!self.closed) self.connect(); }, wait);
  };

  Echo.prototype.setState = function (s) {
    if (this.state === s) return;
    this.state = s;
    for (var i = 0; i < this.stateListeners.length; i++) this.stateListeners[i](s);
  };

  /** state changes: 'connected', 'unavailable' (reconnecting) */
  Echo.prototype.onState = function (fn) { this.stateListeners.push(fn); fn(this.state); return this; };

  Echo.prototype.send = function (event, data, channel) {
    if (!this.ws || this.ws.readyState !== 1) return false;
    var m = { event: event, data: data };
    if (channel) m.channel = channel;
    this.ws.send(JSON.stringify(m));
    return true;
  };

  Echo.prototype.onMessage = function (raw) {
    var m;
    try { m = JSON.parse(raw); } catch (e) { return; }
    var data = m.data;
    if (typeof data === 'string') { try { data = JSON.parse(data); } catch (e) { /* plain text */ } }
    if (m.event === 'pusher:connection_established') {
      this.socket_id = data.socket_id;
      this.retry = 0;
      this.setState('connected');
      this.keepAlive((data.activity_timeout || 30) * 1000);
      for (var name in this.channels) this.channels[name].subscribe();
      return;
    }
    this.keepAlive();
    if (m.event === 'pusher:ping') { this.send('pusher:pong', {}); return; }
    if (m.event === 'pusher:pong') return;
    if (m.event === 'pusher:error') {
      var c = m.channel && this.channels[m.channel];
      if (c) c.fail(data); else if (g.console) g.console.warn('phpn echo:', data && data.message);
      return;
    }
    var ch = m.channel && this.channels[m.channel];
    if (ch) ch.handle(m.event, data, m);
  };

  Echo.prototype.keepAlive = function (ms) {
    var self = this;
    if (ms) this.activity = ms;
    clearTimeout(this.pinger);
    this.pinger = setTimeout(function () { self.send('pusher:ping', {}); }, this.activity || 30000);
  };

  Echo.prototype.eventName = function (event) {
    if (event.charAt(0) === '.' || event.charAt(0) === '\\') return event.slice(1);
    return this.namespace ? (this.namespace + '.' + event).replace(/\./g, '\\') : event;
  };

  Echo.prototype.subscribe = function (name, type) {
    if (!this.channels[name]) {
      var ch = type === 'presence' ? new PresenceChannel(this, name) : new Channel(this, name);
      this.channels[name] = ch;
      ch.subscribe();
    }
    return this.channels[name];
  };

  /** a public channel */
  Echo.prototype.channel = function (name) { return this.subscribe(name, 'public'); };
  /** a private channel (authorized by routes/channels.php) */
  Echo.prototype['private'] = function (name) { return this.subscribe('private-' + name, 'private'); };
  /** a presence channel: here(), joining(), leaving() */
  Echo.prototype.join = function (name) { return this.subscribe('presence-' + name, 'presence'); };
  Echo.prototype.leaveChannel = function (full) {
    if (!this.channels[full]) return;
    this.send('pusher:unsubscribe', { channel: full });
    delete this.channels[full];
  };
  /** leaves the channel in every form (public, private-, presence-) */
  Echo.prototype.leave = function (name) {
    this.leaveChannel(name);
    this.leaveChannel('private-' + name);
    this.leaveChannel('presence-' + name);
  };
  Echo.prototype.socketId = function () { return this.socket_id; };
  Echo.prototype.connected = function () { return this.state === 'connected'; };
  Echo.prototype.disconnect = function () { this.closed = true; clearTimeout(this.pinger); if (this.ws) this.ws.close(); };

  /** same-origin fetch() requests carry X-Socket-ID (and X-CSRF-TOKEN from <meta name="csrf-token">) */
  Echo.prototype.interceptFetch = function () {
    var self = this;
    var orig = g.fetch;
    var wrapped = function (input, init) {
      var url = typeof input === 'string' ? input : (input && input.url) || '';
      var same = !/^https?:/i.test(url) || (g.location && url.indexOf(g.location.origin) === 0);
      if (same && self.socket_id) {
        init = init || {};
        var h = new g.Headers(init.headers || (typeof input !== 'string' && input.headers) || {});
        if (!h.has('X-Socket-ID')) h.set('X-Socket-ID', self.socket_id);
        init.headers = h;
      }
      return orig.call(this, input, init);
    };
    wrapped.__phpnEcho = true;
    g.fetch = wrapped;
  };

  Echo.prototype.authorize = function (name, done) {
    var headers = { 'Content-Type': 'application/json', 'Accept': 'application/json' };
    var meta = g.document && g.document.querySelector('meta[name="csrf-token"]');
    if (meta) headers['X-CSRF-TOKEN'] = meta.getAttribute('content');
    var extra = this.auth.headers || {};
    for (var k in extra) headers[k] = extra[k];
    var body = { socket_id: this.socket_id, channel_name: name };
    var params = this.auth.params || {};
    for (var p in params) body[p] = typeof params[p] === 'function' ? params[p]() : params[p];
    g.fetch(this.authEndpoint, { method: 'POST', headers: headers, body: JSON.stringify(body), credentials: 'same-origin' })
      .then(function (r) { return r.ok ? r.json() : Promise.reject(new Error('authorization failed: HTTP ' + r.status)); })
      .then(function (d) { done(null, d); }, function (e) { done(e); });
  };

  function Channel(echo, name) {
    this.echo = echo;
    this.name = name;
    this.listeners = [];
    this.subscribedFns = [];
    this.errorFns = [];
    this.isSubscribed = false;
  }

  Channel.prototype.subscribe = function () {
    var self = this;
    var e = this.echo;
    if (!e.socket_id) return;
    this.isSubscribed = false;
    if (this.name.indexOf('private-') !== 0 && this.name.indexOf('presence-') !== 0) {
      e.send('pusher:subscribe', { channel: this.name });
      return;
    }
    var sid = e.socket_id;
    e.authorize(this.name, function (err, d) {
      if (e.socket_id !== sid || e.channels[self.name] !== self) return;
      if (err) { self.fail({ message: err.message }); return; }
      var data = { channel: self.name, auth: d.auth };
      if (d.channel_data) data.channel_data = d.channel_data;
      e.send('pusher:subscribe', data);
    });
  };

  Channel.prototype.fail = function (err) {
    for (var i = 0; i < this.errorFns.length; i++) this.errorFns[i](err);
    if (!this.errorFns.length && g.console) g.console.warn('phpn echo: ' + this.name + ': ' + (err && err.message));
  };

  Channel.prototype.handle = function (event, data, m) {
    if (event === 'pusher_internal:subscription_succeeded') {
      this.isSubscribed = true;
      this.succeeded(data);
      for (var i = 0; i < this.subscribedFns.length; i++) this.subscribedFns[i]();
      return;
    }
    this.emit(event, data, m);
  };

  Channel.prototype.succeeded = function () {};

  Channel.prototype.emit = function (event, data) {
    var short = event.slice(event.lastIndexOf('\\') + 1);
    for (var i = 0; i < this.listeners.length; i++) {
      var l = this.listeners[i];
      if (l.name === '*' || l.name === event || (l.loose && l.short === short)) l.fn(data, event);
    }
  };

  /** listen('OrderShipped', fn): App\Events\OrderShipped — or any event of that class name; '.name' — exactly this name */
  Channel.prototype.listen = function (event, fn) {
    var exact = event.charAt(0) === '.';
    this.listeners.push({ name: this.echo.eventName(event), short: event, loose: !exact, fn: fn });
    return this;
  };
  Channel.prototype.listenToAll = function (fn) { this.listeners.push({ name: '*', fn: function (d, e) { fn(e, d); } }); return this; };
  Channel.prototype.stopListening = function (event, fn) {
    var name = this.echo.eventName(event);
    this.listeners = this.listeners.filter(function (l) { return !((l.name === name || l.name === 'client-' + event) && (!fn || l.fn === fn)); });
    return this;
  };
  Channel.prototype.subscribed = function (fn) { this.subscribedFns.push(fn); if (this.isSubscribed) fn(); return this; };
  Channel.prototype.error = function (fn) { this.errorFns.push(fn); return this; };
  /** client events (private and presence channels): sent to the other subscribers directly */
  Channel.prototype.whisper = function (event, data) { this.echo.send('client-' + event, data, this.name); return this; };
  Channel.prototype.listenForWhisper = function (event, fn) {
    this.listeners.push({ name: 'client-' + event, fn: fn });
    return this;
  };

  function PresenceChannel(echo, name) {
    Channel.call(this, echo, name);
    this.members = {};
    this.hereFns = [];
    this.joiningFns = [];
    this.leavingFns = [];
  }
  PresenceChannel.prototype = Object.create(Channel.prototype);

  PresenceChannel.prototype.list = function () {
    var out = [];
    for (var id in this.members) out.push(this.members[id]);
    return out;
  };

  PresenceChannel.prototype.succeeded = function (data) {
    var p = (data && data.presence) || {};
    this.members = {};
    var hash = p.hash || {};
    for (var id in hash) this.members[id] = hash[id];
    var list = this.list();
    for (var i = 0; i < this.hereFns.length; i++) this.hereFns[i](list);
  };

  PresenceChannel.prototype.handle = function (event, data, m) {
    var i;
    if (event === 'pusher_internal:member_added') {
      this.members[data.user_id] = data.user_info;
      for (i = 0; i < this.joiningFns.length; i++) this.joiningFns[i](data.user_info);
      return;
    }
    if (event === 'pusher_internal:member_removed') {
      var info = this.members[data.user_id];
      delete this.members[data.user_id];
      for (i = 0; i < this.leavingFns.length; i++) this.leavingFns[i](info);
      return;
    }
    Channel.prototype.handle.call(this, event, data, m);
  };

  /** here(users): everyone in the channel, on (re)subscribing */
  PresenceChannel.prototype.here = function (fn) { this.hereFns.push(fn); if (this.isSubscribed) fn(this.list()); return this; };
  PresenceChannel.prototype.joining = function (fn) { this.joiningFns.push(fn); return this; };
  PresenceChannel.prototype.leaving = function (fn) { this.leavingFns.push(fn); return this; };

  Echo.Channel = Channel;
  Echo.PresenceChannel = PresenceChannel;
  if (typeof module === 'object' && module.exports) module.exports = Echo;
  else g.Echo = Echo;
})(typeof window !== 'undefined' ? window : globalThis);
JS;
    }
}

namespace Phpn;

use Phpn\Broadcasting\AnonymousEvent;
use Phpn\Broadcasting\Channel;
use Phpn\Broadcasting\Hub;
use Phpn\Broadcasting\PendingBroadcast;
use Phpn\Broadcasting\PusherServer;
use Phpn\Broadcasting\ShouldBroadcast;
use Phpn\Http\Request;
use Phpn\Http\Response;
use Phpn\Http\WebSocket;
use Phpn\Web\Db;

/**
 * Broadcasting: channel authorization (routes/channels.php), the /broadcasting/auth endpoint, the Pusher-protocol
 * WebSocket endpoint (/app/{key}), and sending events.
 */
final class Broadcast
{
    /** @var array<string, array{0: string, 1: \Closure, 2: bool}> pattern -> [regex, callback, guests] */
    public static array $channels = [];
    /**
     * where the routes go and the auth route's middleware. Without middleware a request that carries the session cookie
     * (and no Authorization header) must still send the CSRF token (X-CSRF-TOKEN; echo.js takes <meta name="csrf-token">)
     */
    public static string $prefix = '/broadcasting';
    public static array $middleware = [];
    /** @var list<PendingBroadcast> broadcast() calls of the current request, sent after it */
    private static array $pending = [];
    /** @var ?list<array{event: string, channels: list<string>, data: array, except: ?string}> Broadcast::fake() */
    private static ?array $fake = null;
    private static bool $enabled = false;
    private static array $installed = [];
    private static bool $hooked = false;
    private static string $key = '';
    private static string $secret = '';

    /**
     * who may subscribe to a private / presence channel: Broadcast::channel('orders.{id}', fn (User $user, $id) => bool);
     * a presence channel's callback returns the member's info (an array) or false. {params} are passed in order.
     * $guests: the callback runs for guests too ($user null; a presence member then needs an 'id' in its info,
     * otherwise the socket id is used).
     */
    public static function channel(string $pattern, callable $callback, bool $guests = false): void
    {
        self::enable();
        $re = preg_replace_callback('/\\\\\{(\w+)\\\\\}/', fn ($m) => '([^.]+)', preg_quote($pattern, '#'));
        self::$channels[$pattern] = ['#^' . $re . '$#', \Closure::fromCallable($callback), $guests];
    }

    /**
     * the broadcasting routes: POST {prefix}/auth, GET {prefix}/echo.js and the WebSocket /app/{key} (added when the
     * server starts; a project with routes/channels.php gets them without this call)
     */
    public static function routes(array|string $middleware = [], string $prefix = '/broadcasting'): void
    {
        self::$middleware = (array)$middleware;
        self::$prefix = '/' . trim($prefix, '/');
        self::enable();
    }

    /** @internal routes/channels.php in the project (bootstrap) — or channel() / routes() */
    public static function enable(): void
    {
        if (self::$enabled) {
            return;
        }
        self::$enabled = true;
        Server::$booting[] = fn (Server $s) => self::install($s);
        $s = Web\Site::$server;
        if ($s instanceof Server && $s->isBooted()) {
            self::install($s);
        }
    }

    /** @internal adds the routes and the WebSocket endpoint to the server */
    public static function install(Server $s): void
    {
        $id = spl_object_id($s);
        if (isset(self::$installed[$id])) {
            return;
        }
        self::$installed[$id] = true;
        self::key();
        self::secret(); // before the workers start: every worker shares the secret
        $p = self::$prefix === '/' ? '' : self::$prefix;
        $s->post("$p/auth", fn (Request $r) => $r->header('authorization') === null && Cookie::get(Session::$cookie) !== null
            ? Csrf::handle($r, fn (Request $x) => self::auth($x)) // signed in by the session cookie: the page's CSRF token too
            : self::auth($r), middleware: self::$middleware);
        $s->get("$p/echo.js", fn () => new Response(str_replace('__PHPN_KEY__', self::key(), Broadcasting\EchoScript::source()), 200,
            ['Content-Type' => 'application/javascript; charset=utf-8', 'Cache-Control' => 'no-cache']));
        $s->ws('/app/' . self::key(),
            fn (WebSocket $ws, string $m) => PusherServer::message($ws, $m),
            fn (WebSocket $ws) => PusherServer::open($ws),
            fn (WebSocket $ws, int $code) => PusherServer::close($ws));
        $s->starting[] = fn (Http\Server $srv) => PusherServer::start($srv);
        $s->stopping[] = fn () => PusherServer::stop();
        self::hook();
    }

    private static function hook(): void
    {
        if (!self::$hooked) {
            self::$hooked = true;
            Http\Server::$terminating[] = fn () => self::flush();
            register_shutdown_function(fn () => self::flush());
        }
    }

    /** the app key (the WebSocket path /app/{key}): BROADCAST_KEY, PUSHER_APP_KEY or REVERB_APP_KEY; default "phpn" */
    public static function key(): string
    {
        if (self::$key === '') {
            self::$key = (string)(getenv('BROADCAST_KEY') ?: getenv('PUSHER_APP_KEY') ?: getenv('REVERB_APP_KEY') ?: 'phpn');
        }
        return self::$key;
    }

    /** signs channel authorizations: BROADCAST_SECRET (PUSHER_APP_SECRET, REVERB_APP_SECRET), else derived from APP_KEY */
    public static function secret(): string
    {
        if (self::$secret === '') {
            $env = (string)(getenv('BROADCAST_SECRET') ?: getenv('PUSHER_APP_SECRET') ?: getenv('REVERB_APP_SECRET') ?: '');
            if ($env !== '') {
                self::$secret = $env;
            } elseif (getenv('APP_KEY') || Db::$default !== null) {
                self::$secret = hash_hmac('sha256', 'phpn-broadcast', Security::key());
            } else {
                self::$secret = bin2hex(random_bytes(32)); // no key anywhere: this server's lifetime (shared by its workers)
            }
        }
        return self::$secret;
    }

    /** "key:hmac" — what /broadcasting/auth returns and the WebSocket endpoint checks */
    public static function signature(string $socketId, string $channel, ?string $channelData = null): string
    {
        $s = "$socketId:$channel" . ($channelData !== null ? ":$channelData" : '');
        return self::key() . ':' . hash_hmac('sha256', $s, self::secret());
    }

    /** the socket id of the client that made the current request (X-Socket-ID header) */
    public static function socket(): ?string
    {
        $id = RequestContext::$request?->header('x-socket-id');
        return is_string($id) && preg_match('/^\d+\.\d+$/', $id) ? $id : null;
    }

    /**
     * a field of the authorization request (channel callbacks): the client's extra params — EchoClient::connect(params: ...),
     * Echo's auth.params — e.g. a guest's display name: fn (?User $u, $room) => ['name' => Broadcast::input('name', 'guest')]
     */
    public static function input(string $key, mixed $default = null): mixed
    {
        return RequestContext::$request?->input($key, $default) ?? $default;
    }

    /** POST /broadcasting/auth {socket_id, channel_name}: {"auth": "key:signature"} (+ channel_data for presence) or 403 */
    public static function auth(Request $r): Response
    {
        $sid = (string)$r->input('socket_id', '');
        $channel = (string)$r->input('channel_name', '');
        if (!preg_match('/^\d+\.\d+$/', $sid) || $channel === '') {
            return Response::json(['error' => 'socket_id and channel_name are required'], 422);
        }
        $presence = str_starts_with($channel, 'presence-');
        $name = $presence ? substr($channel, 9) : (str_starts_with($channel, 'private-') ? substr($channel, 8) : null);
        if ($name === null) {
            return Response::json(['auth' => '']); // a public channel needs no authorization
        }
        $user = Auth::instance()->user();
        foreach (self::$channels as [$re, $cb, $guests]) {
            if (!preg_match($re, $name, $m)) {
                continue;
            }
            if ($user === null && !$guests) {
                break;
            }
            $result = $cb($user, ...array_slice($m, 1));
            if ($result === false || $result === null) {
                break;
            }
            if (!$presence) {
                return Response::json(['auth' => self::signature($sid, $channel)]);
            }
            $info = is_array($result) ? $result : ($result instanceof \JsonSerializable ? $result->jsonSerialize() : []);
            $uid = $user !== null ? $user->id : ($info['id'] ?? $sid);
            $data = json_encode(['user_id' => $uid, 'user_info' => $info ?: new \stdClass()], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            return Response::json(['auth' => self::signature($sid, $channel, $data), 'channel_data' => $data]);
        }
        return Response::json(['error' => 'Forbidden'], 403);
    }

    /** broadcast(new X): sent after the current request; ->toOthers() on the result */
    public static function event(object $event): PendingBroadcast
    {
        self::flush(); // an earlier broadcast() of this request goes first
        $p = new PendingBroadcast($event, property_exists($event, 'socket') ? $event->socket : null);
        self::$pending[] = $p;
        self::hook();
        return $p;
    }

    /** Broadcast::on('orders.1')->as('OrderUpdated')->with([...])->toOthers()->send() */
    public static function on(mixed ...$channels): AnonymousEvent
    {
        $list = [];
        foreach ($channels as $c) {
            foreach (is_array($c) ? $c : [$c] as $one) {
                $list[] = $one;
            }
        }
        return new AnonymousEvent($list);
    }

    /** sends the broadcasts queued by broadcast() (after each request, job and WebSocket callback) */
    public static function flush(): void
    {
        while (self::$pending) {
            self::sendPending(array_shift(self::$pending));
        }
    }

    /** @internal */
    public static function sendPending(PendingBroadcast $p): void
    {
        if ($p->sent) {
            return;
        }
        $p->sent = true;
        $e = $p->event;
        if (!$e instanceof ShouldBroadcast) {
            throw new \InvalidArgumentException(get_class($e) . ' does not implement Phpn\Broadcasting\ShouldBroadcast');
        }
        if (method_exists($e, 'broadcastWhen') && !$e->broadcastWhen()) {
            return;
        }
        $name = method_exists($e, 'broadcastAs') ? (string)$e->broadcastAs() : get_class($e);
        if (method_exists($e, 'broadcastWith')) {
            $data = (array)$e->broadcastWith();
        } else {
            $data = get_object_vars($e);
            unset($data['socket'], $data['broadcastQueue'], $data['connection']);
        }
        self::send($e->broadcastOn(), $name, $data, $p->except);
    }

    /**
     * sends an event now: to this worker's subscribers and every other worker of the server
     * @param Channel|string|Model|array $channels
     */
    public static function send(mixed $channels, string $event, mixed $data = [], ?string $except = null): void
    {
        $names = self::channelNames($channels);
        if (!$names) {
            return;
        }
        $payload = is_string($data) ? $data : json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (self::$fake !== null) {
            self::$fake[] = ['event' => $event, 'channels' => $names, 'data' => json_decode($payload, true), 'except' => $except];
            return;
        }
        if (PusherServer::$server !== null) {
            PusherServer::deliver($names, $event, $payload, $except);
        }
        Hub::publish(['t' => 'ev', 'n' => Hub::$node, 'ch' => $names, 'e' => $event, 'd' => $payload, 'x' => $except]);
    }

    /** @return list<string> */
    public static function channelNames(mixed $channels): array
    {
        $out = [];
        foreach (is_array($channels) ? $channels : [$channels] as $c) {
            if ($c instanceof Channel) {
                $out[] = $c->name;
            } elseif ($c instanceof Model) {
                $out[] = 'private-' . (method_exists($c, 'broadcastChannel') ? $c->broadcastChannel() : str_replace('\\', '.', get_class($c)) . '.' . $c->id);
            } elseif (is_string($c) && $c !== '') {
                $out[] = $c;
            }
        }
        return array_values(array_unique($out));
    }

    /** tests: record broadcasts instead of sending them (Broadcast::broadcasted() lists them) */
    public static function fake(): void
    {
        self::$fake = [];
        self::hook();
    }

    /**
     * the recorded broadcasts (after fake()), optionally only one event (its name or class)
     * @return list<array{event: string, channels: list<string>, data: mixed, except: ?string}>
     */
    public static function broadcasted(?string $event = null): array
    {
        self::flush();
        $out = [];
        foreach (self::$fake ?? [] as $b) {
            if ($event === null || $b['event'] === $event || str_ends_with($b['event'], '\\' . $event)) {
                $out[] = $b;
            }
        }
        return $out;
    }

    /** the members of a presence channel this server knows of (every worker's): list of [user_id, user_info] */
    public static function members(string $channel): array
    {
        $ch = str_starts_with($channel, 'presence-') ? $channel : "presence-$channel";
        $out = [];
        foreach (PusherServer::$members[$ch] ?? [] as $m) {
            $out[] = ['user_id' => $m['id'], 'user_info' => $m['info']];
        }
        return $out;
    }

    /** WebSocket clients connected to this worker */
    public static function connections(): int
    {
        return count(PusherServer::$sockets);
    }
}

/**
 * Events: Event::listen(OrderShipped::class, fn (OrderShipped $e) => ...); event(new OrderShipped($order)) or
 * OrderShipped::dispatch($order) calls the listeners, and broadcasts the event when it implements ShouldBroadcast.
 */
final class Event
{
    /** @var array<string, list<\Closure>> */
    private static array $listeners = [];
    /** @var ?list<object> Event::fake() */
    private static ?array $faked = null;

    public static function listen(string $event, callable $listener): void
    {
        self::$listeners[ltrim($event, '\\')][] = \Closure::fromCallable($listener);
    }

    public static function dispatch(object $event): void
    {
        if (self::$faked !== null) {
            self::$faked[] = $event;
            return;
        }
        foreach (self::$listeners as $name => $fns) {
            if ($event instanceof $name) {
                foreach ($fns as $fn) {
                    if ($fn($event) === false) {
                        return;
                    }
                }
            }
        }
        if ($event instanceof ShouldBroadcast) {
            Broadcast::event($event);
        }
    }

    public static function hasListeners(string $event): bool
    {
        return isset(self::$listeners[ltrim($event, '\\')]);
    }

    /** removes every listener (tests) */
    public static function forget(): void
    {
        self::$listeners = [];
    }

    /** tests: record dispatched events instead of running listeners or broadcasting; Event::dispatched(X::class) */
    public static function fake(): void
    {
        self::$faked = [];
    }

    /** @return list<object> */
    public static function dispatched(?string $class = null): array
    {
        $out = [];
        foreach (self::$faked ?? [] as $e) {
            if ($class === null || $e instanceof $class) {
                $out[] = $e;
            }
        }
        return $out;
    }
}
