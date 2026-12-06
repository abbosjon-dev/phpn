<?php
// phpn: the app side of broadcasting (docs/server/broadcasting.md) — a Laravel Echo-style client for the Pusher protocol
// on top of ws() (lib/Ws.php), so it runs wherever ws() does: desktop, Android, iOS and the browser (web target).
//
//   EchoClient::connect('http://127.0.0.1:8080', token: $token);         // once (default: PHPN_ECHO_URL or 127.0.0.1:8080)
//   EchoClient::private("orders.$id")->listen('OrderShipped', fn (array $e) => $this->status = $e['status']);
//   EchoClient::join("chat.$room")
//       ->here(fn (array $users) => $this->online = $users)
//       ->joining(fn (array $user) => ...)->leaving(fn (array $user) => ...)
//       ->listen('MessageSent', fn (array $e) => $this->messages[] = $e['message']);
//   EchoClient::channel('news')->listen('.Published', fn ($e) => ...);  // ".Name": exactly this event name
//
// (`Echo` is a reserved word in PHP, hence EchoClient.) Callbacks run inside the UI loop like other ws() handlers, so a
// store that changes its properties there is redrawn. Once connected, http($url) requests carry X-Socket-ID, so the
// server's broadcast(...)->toOthers() leaves this app out.

namespace Phpn;

use Phpn\Net\Client;
use Phpn\Net\FetchError;
use Phpn\Net\Ws;

/** static access to the default connection */
final class EchoClient
{
    private static ?EchoConnection $default = null;

    /**
     * the connection (and the default one from now on). $url: the server (http:// or https://); $token: a Bearer token
     * for /broadcasting/auth (private and presence channels); $params: extra fields of the authorization request.
     */
    public static function connect(string $url = '', string $key = '', ?string $token = null, array $headers = [], array $params = [],
        string $authEndpoint = '/broadcasting/auth', string $namespace = 'App\\Events'): EchoConnection
    {
        self::$default?->disconnect();
        $url = $url !== '' ? $url : (string)(getenv('PHPN_ECHO_URL') ?: 'http://127.0.0.1:8080');
        $key = $key !== '' ? $key : (string)(getenv('PHPN_ECHO_KEY') ?: 'phpn');
        if ($token !== null) {
            $headers['Authorization'] = "Bearer $token";
        }
        return self::$default = new EchoConnection($url, $key, $headers, $params, $authEndpoint, $namespace);
    }

    public static function connection(): EchoConnection
    {
        return self::$default ?? self::connect();
    }

    /** a public channel */
    public static function channel(string $name): EchoChannel
    {
        return self::connection()->channel($name);
    }

    /** a private channel: routes/channels.php on the server decides */
    public static function private(string $name): EchoChannel
    {
        return self::connection()->private($name);
    }

    /** a presence channel: here(), joining(), leaving() */
    public static function join(string $name): EchoChannel
    {
        return self::connection()->join($name);
    }

    /** leaves the channel (public, private and presence forms) */
    public static function leave(string $name): void
    {
        self::connection()->leave($name);
    }

    /** this connection's socket id (null until connected): the X-Socket-ID header of requests */
    public static function socketId(): ?string
    {
        return self::$default?->socketId;
    }

    public static function connected(): bool
    {
        return self::$default !== null && self::$default->socketId !== null;
    }

    /** the token for authorizing channels (after sign-in); channels subscribe again with it */
    public static function token(?string $token): void
    {
        self::connection()->setToken($token);
    }

    public static function disconnect(): void
    {
        self::$default?->disconnect();
        self::$default = null;
    }
}

/** one connection to a broadcasting server (ws://host/app/{key}, Pusher protocol 7) */
final class EchoConnection
{
    public Ws $ws;
    public ?string $socketId = null;
    /** @var array<string, EchoChannel> full channel name -> channel */
    public array $channels = [];
    /** the last pusher:error message */
    public string $error = '';
    private Client $auth;

    public function __construct(public string $url, public string $key = 'phpn', public array $headers = [], public array $params = [],
        public string $authEndpoint = '/broadcasting/auth', public string $namespace = 'App\\Events')
    {
        $this->url = rtrim($url, '/');
        $this->auth = new Client($this->url, $headers + ['Accept' => 'application/json']);
        $wsUrl = (string)preg_replace('#^http#', 'ws', $this->url) . "/app/$key?protocol=7&client=phpn&version=1.0";
        $this->ws = new Ws($wsUrl);
        $this->ws->retry = 1.0;
        $this->ws->on(fn (mixed $m) => $this->receive($m));
    }

    public function channel(string $name): EchoChannel
    {
        return $this->subscribe($name);
    }

    public function private(string $name): EchoChannel
    {
        return $this->subscribe(str_starts_with($name, 'private-') ? $name : "private-$name");
    }

    public function join(string $name): EchoChannel
    {
        return $this->subscribe(str_starts_with($name, 'presence-') ? $name : "presence-$name");
    }

    public function leave(string $name): void
    {
        foreach ([$name, "private-$name", "presence-$name"] as $full) {
            if (isset($this->channels[$full])) {
                $this->send('pusher:unsubscribe', ['channel' => $full]);
                unset($this->channels[$full]);
            }
        }
    }

    public function setToken(?string $token): void
    {
        if ($token === null) {
            unset($this->auth->headers['Authorization']);
        } else {
            $this->auth->headers['Authorization'] = "Bearer $token";
        }
        foreach ($this->channels as $ch) {
            if ($ch->kind !== 'public') {
                $ch->subscribe();
            }
        }
    }

    public function connected(): bool
    {
        return $this->socketId !== null && $this->ws->connected;
    }

    public function disconnect(): void
    {
        $this->ws->close();
        $this->socketId = null;
    }

    private function subscribe(string $full): EchoChannel
    {
        if (!isset($this->channels[$full])) {
            $this->channels[$full] = new EchoChannel($this, $full);
            $this->channels[$full]->subscribe();
        }
        return $this->channels[$full];
    }

    /** @internal a protocol message */
    public function send(string $event, mixed $data, ?string $channel = null): bool
    {
        if ($this->socketId === null) {
            return false;
        }
        $m = ['event' => $event, 'data' => $data];
        if ($channel !== null) {
            $m['channel'] = $channel;
        }
        $this->ws->send(json_encode($m, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        return true;
    }

    /** @internal POST /broadcasting/auth for this socket; $done(?array $reply, ?string $error) */
    public function authorize(string $channel, \Closure $done): void
    {
        $sid = $this->socketId;
        $this->auth->async()->post($this->authEndpoint, ['socket_id' => $sid, 'channel_name' => $channel] + $this->params)
            ->then(function (mixed $reply) use ($sid, $done) {
                if ($sid === $this->socketId) {
                    $done(is_array($reply) ? $reply : [], null);
                }
            })
            ->catch(function (FetchError $e) use ($sid, $done) {
                if ($sid === $this->socketId) {
                    $done(null, $e->status > 0 ? "authorization failed: HTTP {$e->status}" : $e->getMessage());
                }
            });
    }

    /** listen('OrderShipped') -> App\Events\OrderShipped; '.name' -> exactly "name" */
    public function eventName(string $event): string
    {
        if (str_starts_with($event, '.') || str_starts_with($event, '\\')) {
            return substr($event, 1);
        }
        return $this->namespace !== '' ? rtrim(str_replace('.', '\\', $this->namespace), '\\') . '\\' . $event : $event;
    }

    private function receive(mixed $m): void
    {
        if (!is_array($m) || !is_string($m['event'] ?? null)) {
            return;
        }
        $event = $m['event'];
        $data = $m['data'] ?? null;
        if (is_string($data)) {
            $d = json_decode($data, true);
            if ($d !== null || $data === 'null') {
                $data = $d;
            }
        }
        if ($event === 'pusher:connection_established') {
            $this->socketId = (string)($data['socket_id'] ?? '');
            $this->error = '';
            Client::for($this->url)->header('X-Socket-ID', $this->socketId); // http($url)->...: broadcast()->toOthers()
            foreach ($this->channels as $ch) {
                $ch->subscribe();
            }
            return;
        }
        if ($event === 'pusher:ping') {
            $this->send('pusher:pong', []);
            return;
        }
        if ($event === 'pusher:error') {
            $this->error = is_array($data) ? (string)($data['message'] ?? '') : (string)$data;
            $ch = $this->channels[(string)($m['channel'] ?? '')] ?? null;
            $ch?->fail($this->error);
            return;
        }
        $ch = $this->channels[(string)($m['channel'] ?? '')] ?? null;
        $ch?->handle($event, $data);
    }
}

/** a subscribed channel: listen(), and for presence channels here() / joining() / leaving() */
final class EchoChannel
{
    /** public | private | presence */
    public string $kind;
    public bool $subscribed = false;
    /** presence: user id -> user info */
    public array $members = [];
    /** @var list<array{0: string, 1: string, 2: bool, 3: \Closure}> [full event name, short name, loose match, fn] */
    private array $listeners = [];
    private array $hooks = ['here' => [], 'joining' => [], 'leaving' => [], 'subscribed' => [], 'error' => []];

    public function __construct(public EchoConnection $echo, public string $name)
    {
        $this->kind = str_starts_with($name, 'presence-') ? 'presence' : (str_starts_with($name, 'private-') ? 'private' : 'public');
    }

    /** @internal (re)subscribes on the current socket */
    public function subscribe(): void
    {
        $this->subscribed = false;
        if ($this->echo->socketId === null) {
            return; // sent once connected
        }
        if ($this->kind === 'public') {
            $this->echo->send('pusher:subscribe', ['channel' => $this->name]);
            return;
        }
        $this->echo->authorize($this->name, function (?array $reply, ?string $error) {
            if ($error !== null || !isset($reply['auth'])) {
                $this->fail($error ?? 'authorization failed');
                return;
            }
            $data = ['channel' => $this->name, 'auth' => $reply['auth']];
            if (isset($reply['channel_data'])) {
                $data['channel_data'] = $reply['channel_data'];
            }
            $this->echo->send('pusher:subscribe', $data);
        });
    }

    /** listen('OrderShipped', fn (array $data) => ...): App\Events\OrderShipped or any event of that class name; '.Name' — exactly */
    public function listen(string $event, \Closure $fn): static
    {
        $this->listeners[] = [$this->echo->eventName($event), ltrim($event, '.\\'), !str_starts_with($event, '.'), $fn];
        return $this;
    }

    public function stopListening(string $event): static
    {
        $full = $this->echo->eventName($event);
        $this->listeners = array_values(array_filter($this->listeners, fn (array $l) => $l[0] !== $full && $l[0] !== "client-$event"));
        return $this;
    }

    /** client events of the other subscribers (whisper()) */
    public function listenForWhisper(string $event, \Closure $fn): static
    {
        $this->listeners[] = ["client-$event", "client-$event", false, $fn];
        return $this;
    }

    /** a client event straight to the other subscribers (private and presence channels) */
    public function whisper(string $event, mixed $data = []): static
    {
        $this->echo->send("client-$event", $data, $this->name);
        return $this;
    }

    /** presence: $fn(list of user infos) — everyone here, after each (re)subscribe */
    public function here(\Closure $fn): static
    {
        $this->hooks['here'][] = $fn;
        if ($this->subscribed) {
            $fn(array_values($this->members));
        }
        return $this;
    }

    /** presence: $fn(user info) when someone joins */
    public function joining(\Closure $fn): static
    {
        $this->hooks['joining'][] = $fn;
        return $this;
    }

    /** presence: $fn(user info) when someone leaves */
    public function leaving(\Closure $fn): static
    {
        $this->hooks['leaving'][] = $fn;
        return $this;
    }

    public function subscribed(\Closure $fn): static
    {
        $this->hooks['subscribed'][] = $fn;
        if ($this->subscribed) {
            $fn();
        }
        return $this;
    }

    /** $fn(string $message): authorization refused, or the server rejected the subscription */
    public function error(\Closure $fn): static
    {
        $this->hooks['error'][] = $fn;
        return $this;
    }

    /** @internal */
    public function fail(string $message): void
    {
        foreach ($this->hooks['error'] as $fn) {
            $fn($message);
        }
        if (!$this->hooks['error']) {
            fwrite(STDERR, "phpn echo: {$this->name}: $message\n");
        }
    }

    /** @internal */
    public function handle(string $event, mixed $data): void
    {
        if ($event === 'pusher_internal:subscription_succeeded') {
            $this->subscribed = true;
            if ($this->kind === 'presence') {
                $this->members = [];
                foreach ((array)($data['presence']['hash'] ?? []) as $id => $info) {
                    $this->members[(string)$id] = $info;
                }
                foreach ($this->hooks['here'] as $fn) {
                    $fn(array_values($this->members));
                }
            }
            foreach ($this->hooks['subscribed'] as $fn) {
                $fn();
            }
            return;
        }
        if ($event === 'pusher_internal:member_added' && is_array($data)) {
            $this->members[(string)$data['user_id']] = $data['user_info'] ?? null;
            foreach ($this->hooks['joining'] as $fn) {
                $fn($data['user_info'] ?? null);
            }
            return;
        }
        if ($event === 'pusher_internal:member_removed' && is_array($data)) {
            $id = (string)$data['user_id'];
            $info = $this->members[$id] ?? null;
            unset($this->members[$id]);
            foreach ($this->hooks['leaving'] as $fn) {
                $fn($info);
            }
            return;
        }
        $short = substr($event, (int)strrpos('\\' . $event, '\\'));
        foreach ($this->listeners as [$full, $name, $loose, $fn]) {
            if ($full === $event || ($loose && $name === $short)) {
                $fn($data);
            }
        }
    }
}
