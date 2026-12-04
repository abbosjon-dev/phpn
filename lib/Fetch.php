<?php
// phpn: HTTP client — http('https://api.example.com')->get('/tasks', cache: true)
// JSON is automatic; error responses are thrown as FetchError; cache: true — returns the last response when offline.

namespace Phpn\Net;

final class Reply
{
    public function __construct(
        public int $status,
        public array $headers,
        public string $body,
        public bool $fromCache = false,
    ) {}

    public function ok(): bool { return $this->status >= 200 && $this->status < 300; }

    public function header(string $name): ?string { return $this->headers[strtolower($name)] ?? null; }

    public function isJson(): bool
    {
        $ct = (string)$this->header('content-type');
        $b = ltrim($this->body);
        return str_contains($ct, 'json') || ($b !== '' && ($b[0] === '{' || $b[0] === '['));
    }

    /** an array for JSON, otherwise text */
    public function data(): mixed
    {
        if ($this->status === 204 || $this->body === '') {
            return null;
        }
        return $this->isJson() ? json_decode($this->body, true) : $this->body;
    }
}

/** HTTP error: status 0 — no network; on 422 $e->fields() — per-field errors */
final class FetchError extends \RuntimeException
{
    public function __construct(string $message, public int $status = 0, public mixed $data = null)
    {
        parent::__construct($message, $status);
    }

    public function offline(): bool { return $this->status === 0; }

    /** server validation errors: ['name' => 'name is required'] */
    public function fields(): array
    {
        return is_array($this->data) ? (array)($this->data['errors'] ?? []) : [];
    }
}

final class Client
{
    /** whether the last request was served from cache (network was down) */
    public bool $offline = false;
    private static array $all = [];

    public function __construct(
        public string $base = '',
        public array $headers = [],
        public float $timeout = 10.0,
        public ?string $cacheDir = null,
    ) {}

    public static function for(string $base): Client
    {
        return self::$all[$base] ??= new Client($base);
    }

    public function withToken(string $token): Client
    {
        $this->headers['Authorization'] = "Bearer $token";
        return $this;
    }

    public function header(string $name, string $value): Client
    {
        $this->headers[$name] = $value;
        return $this;
    }

    public function url(string $path, array $query = []): string
    {
        $u = preg_match('#^https?://#', $path) ? $path : rtrim($this->base, '/') . '/' . ltrim($path, '/');
        if ($query) {
            $u .= (str_contains($u, '?') ? '&' : '?') . http_build_query($query);
        }
        return $u;
    }

    public function get(string $path, array $query = [], bool $cache = false): mixed
    {
        return $this->send('GET', $this->url($path, $query), null, $cache);
    }

    /** queue: true — when offline the request is queued (returns null) and sent later by flush() */
    public function post(string $path, mixed $data = null, bool $queue = false): mixed
    {
        return $this->write('POST', $path, $data, $queue);
    }

    public function put(string $path, mixed $data = null, bool $queue = false): mixed
    {
        return $this->write('PUT', $path, $data, $queue);
    }

    public function patch(string $path, mixed $data = null, bool $queue = false): mixed
    {
        return $this->write('PATCH', $path, $data, $queue);
    }

    public function delete(string $path, bool $queue = false): mixed
    {
        return $this->write('DELETE', $path, null, $queue);
    }

    /** whether the last write was queued */
    public bool $queued = false;
    /** requests the server rejected during flush(): [[method, path, data, error], ...] */
    public array $failed = [];
    private bool $flushing = false;

    private function write(string $method, string $path, mixed $data, bool $queue): mixed
    {
        $this->queued = false;
        if ($queue && $this->pending() > 0 && $this->flush() === -1) {
            // queued requests not sent yet — keep the order
            $this->enqueue($method, $path, $data);
            return null;
        }
        try {
            return $this->send($method, $this->url($path), $data);
        } catch (FetchError $e) {
            if ($queue && $e->offline()) {
                $this->enqueue($method, $path, $data);
                return null;
            }
            throw $e;
        }
    }

    private function queuePath(): string
    {
        return dirname($this->cachePath('')) . '/queue-' . md5($this->base) . '.json';
    }

    private function queue(): array
    {
        $p = $this->queuePath();
        $q = is_file($p) ? json_decode((string)file_get_contents($p), true) : [];
        return is_array($q) ? $q : [];
    }

    private function saveQueue(array $q): void
    {
        $p = $this->queuePath();
        if ($q) {
            @file_put_contents($p, json_encode(array_values($q), JSON_UNESCAPED_UNICODE));
        } elseif (is_file($p)) {
            @unlink($p);
        }
    }

    private function enqueue(string $method, string $path, mixed $data): void
    {
        $q = $this->queue();
        $q[] = [$method, $path, $data, time()];
        $this->saveQueue($q);
        $this->queued = true;
        $this->offline = true;
    }

    /** number of queued requests */
    public function pending(): int
    {
        return count($this->queue());
    }

    /** send the queue: number sent, or -1 if still offline */
    public function flush(): int
    {
        if ($this->flushing) {
            return 0;
        }
        $this->flushing = true;
        $q = $this->queue();
        $sent = 0;
        try {
            while ($q) {
                [$m, $path, $data] = $q[0];
                try {
                    $this->send($m, $this->url($path), $data);
                    $sent++;
                } catch (FetchError $e) {
                    if ($e->offline()) {
                        $this->saveQueue($q);
                        return $sent > 0 ? $sent : -1;
                    }
                    $this->failed[] = [$m, $path, $data, $e->getMessage()];
                }
                array_shift($q);
                $this->saveQueue($q);
            }
        } finally {
            $this->flushing = false;
        }
        return $sent;
    }

    /** raw request: returns a Reply, does not throw on error statuses */
    public function request(string $method, string $path, mixed $data = null): Reply
    {
        [$body, $h] = $this->encode($data);
        $this->offline = false;
        [$st, $hd, $b] = __fetch_send($method, $this->url($path), $h, $body, $this->timeout);
        return new Reply($st, $hd, $b);
    }

    private function encode(mixed $data): array
    {
        $h = $this->headers + ['Accept' => 'application/json', 'User-Agent' => 'phpn'];
        if ($data === null) {
            return [null, $h];
        }
        if (is_string($data)) {
            return [$data, $h];
        }
        $h['Content-Type'] = 'application/json';
        return [json_encode($data, JSON_UNESCAPED_UNICODE), $h];
    }

    private function send(string $method, string $url, mixed $data = null, bool $cache = false): mixed
    {
        [$body, $h] = $this->encode($data);
        $this->offline = false;
        $st = 0;
        $hd = [];
        $b = '';
        $err = '';
        try {
            [$st, $hd, $b] = __fetch_send($method, $url, $h, $body, $this->timeout);
        } catch (FetchError $e) {
            $err = $e->getMessage();
        }
        return $this->finish($url, $st, $hd, $b, $err, $cache);
    }

    /** a finished exchange -> data (JSON decoded), or FetchError; the offline cache applies */
    private function finish(string $url, int $st, array $hd, string $b, string $err, bool $cache): mixed
    {
        $this->offline = false;
        if ($st === 0) {
            if ($cache && ($c = $this->cacheRead($url)) !== null) {
                $this->offline = true;
                return $c;
            }
            throw new FetchError($err !== '' ? $err : "Network error: $url", 0);
        }
        $r = new Reply($st, $hd, $b);
        $d = $r->data();
        if (!$r->ok()) {
            $msg = is_array($d) ? (string)($d['error'] ?? $d['message'] ?? "HTTP $st") : "HTTP $st";
            throw new FetchError($msg, $st, $d);
        }
        if ($cache) {
            $this->cacheWrite($url, $d);
        }
        return $d;
    }

    private ?AsyncClient $async = null;

    /** non-blocking requests: http()->async()->get('/api/tasks')->then(fn ($data) => ...) — see Pending */
    public function async(): AsyncClient
    {
        return $this->async ??= new AsyncClient($this);
    }

    /**
     * @internal (AsyncClient) starts a request without waiting; $raw — the result is a Reply (like request()).
     * Settles from the event loop: the UI loop every frame, or PhpnLoop::run()/wait(), $pending->wait().
     */
    public function startAsync(string $method, string $path, array $query = [], mixed $data = null, bool $cache = false,
                               bool $queue = false, bool $raw = false): Pending
    {
        $p = new Pending();
        if ($queue && $this->pending() > 0) {
            // queued requests not sent yet — keep the order: this one joins the queue (flush() sends it)
            $this->enqueue($method, $path, $data);
            $p->queued = true;
            return $p->watch(function () use ($p): bool {
                $p->resolve(null);
                return true;
            });
        }
        $url = $this->url($path, $query);
        [$body, $h] = $this->encode($data);
        try {
            $id = __fetch_start($method, $url, $h, $body, $this->timeout);
        } catch (FetchError $e) {
            // e.g. an invalid URL: reported through catch() like any other failure
            return $p->watch(function () use ($p, $e): bool {
                $p->reject($e);
                return true;
            });
        }
        return $p->watch(function () use ($p, $id, $method, $path, $url, $data, $cache, $queue, $raw): bool {
            $r = __fetch_poll($id, $url);
            if ($r === null) {
                return false;
            }
            [$st, $hd, $b, $err] = $r;
            $value = null;
            $error = null;
            try {
                if ($raw) {
                    if ($st === 0) {
                        throw new FetchError($err !== '' ? $err : "Network error: $url", 0);
                    }
                    $value = new Reply($st, $hd, $b);
                } else {
                    $value = $this->finish($url, $st, $hd, $b, $err, $cache);
                    $p->offline = $this->offline;
                }
            } catch (FetchError $e) {
                if ($queue && $e->offline()) {
                    $this->enqueue($method, $path, $data);
                    $p->queued = true;
                    $p->offline = true;
                } else {
                    $error = $e;
                }
            }
            if ($error !== null) {
                $p->reject($error);
            } else {
                $p->resolve($value);
            }
            return true;
        }, fn () => __fetch_cancel($id));
    }

    private function cachePath(string $url): string
    {
        // in the browser /tmp is in memory: the cache and the queue go to /data, which persists in IndexedDB
        $tmp = __net_web() && is_dir('/data') ? '/data/.phpn-cache' : sys_get_temp_dir() . '/phpn-cache';
        $dir = $this->cacheDir ?? ((getenv('PHPN_CACHE_DIR') ?: $tmp));
        if (!is_dir($dir)) {
            @mkdir($dir, 0777, true);
        }
        return $dir . '/' . md5($url) . '.json';
    }

    private function cacheWrite(string $url, mixed $data): void
    {
        @file_put_contents($this->cachePath($url), json_encode(['url' => $url, 'time' => time(), 'data' => $data], JSON_UNESCAPED_UNICODE));
    }

    private function cacheRead(string $url): mixed
    {
        $p = $this->cachePath($url);
        if (!is_file($p)) {
            return null;
        }
        $j = json_decode((string)file_get_contents($p), true);
        return is_array($j) && array_key_exists('data', $j) ? $j['data'] : null;
    }

    /** cache time (unix) or null */
    public function cachedAt(string $path, array $query = []): ?int
    {
        $p = $this->cachePath($this->url($path, $query));
        return is_file($p) ? (int)(json_decode((string)file_get_contents($p), true)['time'] ?? 0) : null;
    }
}

/**
 * http()->async(): the same calls as the client, but they return at once with a Pending.
 *   http()->async()->get('/api/tasks')->then(fn ($data) => $this->tasks = $data['tasks'])
 */
final class AsyncClient
{
    public function __construct(public Client $client) {}

    public function get(string $path, array $query = [], bool $cache = false): Pending
    {
        return $this->client->startAsync('GET', $path, $query, null, $cache);
    }

    /** queue: true — offline, the request is queued (see Client::post) and the Pending resolves with null, ->queued */
    public function post(string $path, mixed $data = null, bool $queue = false): Pending
    {
        return $this->client->startAsync('POST', $path, [], $data, false, $queue);
    }

    public function put(string $path, mixed $data = null, bool $queue = false): Pending
    {
        return $this->client->startAsync('PUT', $path, [], $data, false, $queue);
    }

    public function patch(string $path, mixed $data = null, bool $queue = false): Pending
    {
        return $this->client->startAsync('PATCH', $path, [], $data, false, $queue);
    }

    public function delete(string $path, bool $queue = false): Pending
    {
        return $this->client->startAsync('DELETE', $path, [], null, false, $queue);
    }

    /** raw: resolves with a Reply (error statuses included); only a network error rejects */
    public function request(string $method, string $path, mixed $data = null): Pending
    {
        return $this->client->startAsync($method, $path, [], $data, false, false, true);
    }
}

/**
 * The result of an async operation (http()->async()->get(...)), Promise-like:
 *   ->then(fn ($value) => ...)        on success (the decoded data, like the blocking call returns)
 *   ->catch(fn (FetchError $e) => ...) on failure
 *   ->finally(fn () => ...)           always (also after cancel())
 * Callbacks run from the event loop — in a UI app every frame (so store changes show up like after a tap), in a
 * console program inside $pending->wait() or PhpnLoop::run()/wait(). Registered after settling, they run at once.
 * Each method returns the same Pending (callbacks run in the order they were added; return values are ignored).
 */
final class Pending
{
    /** the result (null while pending, after cancel() or on failure) */
    public mixed $value = null;
    public ?\Throwable $error = null;
    public bool $cancelled = false;
    /** a write with queue: true went to the offline queue (value is null) */
    public bool $queued = false;
    /** a get(cache: true) was answered from the offline cache */
    public bool $offline = false;
    private bool $settled = false;
    private bool $waiting = false;
    /** errors are handled elsewhere (Pending::all): no "unhandled" warning */
    private bool $quiet = false;
    private array $onThen = [];
    private array $onCatch = [];
    private array $onFinally = [];
    private ?\Closure $poll = null;
    private ?\Closure $abort = null;
    private int $key = 0;
    /** @var array<int, Pending> operations in flight */
    private static array $active = [];
    private static int $next = 0;
    private static bool $registered = false;

    public function then(\Closure $fn): Pending
    {
        if (!$this->settled) {
            $this->onThen[] = $fn;
        } elseif ($this->error === null && !$this->cancelled) {
            $fn($this->value);
        }
        return $this;
    }

    public function catch(\Closure $fn): Pending
    {
        if (!$this->settled) {
            $this->onCatch[] = $fn;
        } elseif ($this->error !== null) {
            $fn($this->error);
        }
        return $this;
    }

    public function finally(\Closure $fn): Pending
    {
        if (!$this->settled) {
            $this->onFinally[] = $fn;
        } else {
            $fn();
        }
        return $this;
    }

    /** settled: succeeded, failed or cancelled */
    public function done(): bool
    {
        return $this->settled;
    }

    /** stop waiting: then()/catch() callbacks will not run, finally() callbacks do */
    public function cancel(): void
    {
        if ($this->settled) {
            return;
        }
        $a = $this->abort;
        $this->cancelled = true;
        $this->settled = true;
        $this->release();
        if ($a !== null) {
            $a();
        }
        $fin = $this->onFinally;
        $this->onThen = $this->onCatch = $this->onFinally = [];
        foreach ($fin as $f) {
            $f();
        }
    }

    /**
     * Block until settled (console programs, tests) while the loop keeps running other tasks; returns the value or
     * throws the error. $timeout (seconds, 0 — none): when exceeded the operation is cancelled and FetchError thrown.
     */
    public function wait(float $timeout = 0): mixed
    {
        $this->waiting = true;
        $end = $timeout > 0 ? microtime(true) + $timeout : 0;
        while (!$this->settled) {
            \PhpnLoop::run();
            if ($this->settled) {
                break;
            }
            if ($end > 0 && microtime(true) >= $end) {
                $this->cancel();
                $this->waiting = false;
                throw new FetchError('timed out', 0);
            }
            \PhpnLoop::sleep(2);
        }
        $this->waiting = false;
        if ($this->error !== null) {
            throw $this->error;
        }
        return $this->value;
    }

    public function resolve(mixed $value): void
    {
        $this->settle($value, null);
    }

    public function reject(\Throwable $error): void
    {
        $this->settle(null, $error);
    }

    /**
     * All of them (keys kept): resolves with [key => value] once every one succeeded, rejects with the first error.
     * @param array<Pending> $list
     */
    public static function all(array $list): Pending
    {
        foreach ($list as $x) {
            $x->quiet = true;
        }
        $p = new Pending();
        return $p->watch(function () use ($p, $list): bool {
            $out = [];
            foreach ($list as $k => $x) {
                if ($x->error !== null) {
                    foreach ($list as $y) {
                        $y->cancel();
                    }
                    $p->reject($x->error);
                    return true;
                }
                if (!$x->settled) {
                    return false;
                }
                $out[$k] = $x->value;
            }
            $p->resolve($out);
            return true;
        }, function () use ($list): void {
            foreach ($list as $x) {
                $x->cancel();
            }
        });
    }

    /** number of operations in flight */
    public static function inFlight(): int
    {
        return count(self::$active);
    }

    /**
     * @internal $poll() advances the operation and returns true once it has settled this Pending; $abort() stops it.
     * The Pending is polled by the event loop (PhpnLoop) until then.
     */
    public function watch(\Closure $poll, ?\Closure $abort = null): Pending
    {
        if (!self::$registered) {
            self::$registered = true;
            \PhpnLoop::$tasks[] = fn (): bool => Pending::pollAll();
            \PhpnLoop::$idle = function (int $ms): void {
                __fetch_idle($ms);
            };
        }
        $this->poll = $poll;
        $this->abort = $abort;
        $this->key = ++self::$next;
        self::$active[$this->key] = $this;
        \PhpnLoop::$busy++;
        return $this;
    }

    /** one pass over the operations in flight; true — something settled (the UI redraws) */
    public static function pollAll(): bool
    {
        if (!self::$active) {
            return false;
        }
        $changed = false;
        foreach (self::$active as $k => $p) {
            if (!isset(self::$active[$k])) {
                continue; // cancelled by an earlier callback
            }
            $f = $p->poll;
            if ($f !== null && $f()) {
                $changed = true;
            }
        }
        return $changed;
    }

    private function release(): void
    {
        if ($this->key !== 0 && isset(self::$active[$this->key])) {
            unset(self::$active[$this->key]);
            \PhpnLoop::$busy--;
        }
        $this->poll = null;
        $this->abort = null;
    }

    private function settle(mixed $value, ?\Throwable $error): void
    {
        if ($this->settled) {
            return;
        }
        $this->settled = true;
        $this->value = $value;
        $this->error = $error;
        $this->release();
        [$then, $catch, $fin] = [$this->onThen, $this->onCatch, $this->onFinally];
        $this->onThen = $this->onCatch = $this->onFinally = [];
        try {
            if ($error === null) {
                foreach ($then as $f) {
                    $f($value);
                }
            } elseif ($catch) {
                foreach ($catch as $f) {
                    $f($error);
                }
            } elseif (!$this->waiting && !$this->quiet) {
                fwrite(STDERR, 'phpn: unhandled error in an async request (add ->catch()): ' . $error->getMessage() . "\n");
            }
        } finally {
            foreach ($fin as $f) {
                $f();
            }
        }
    }
}

/** response headers (one or more blocks, after redirects) -> [lowercase name => value] */
function __fetch_headers(string $raw): array
{
    $hd = [];
    foreach (explode("\r\n", $raw) as $l) {
        $c = strpos($l, ':');
        if ($c !== false) {
            $hd[strtolower(trim(substr($l, 0, $c)))] = trim(substr($l, $c + 1));
        }
    }
    return $hd;
}

/** HTTP/1.0 request text and [host, port] */
function __fetch_build(string $method, string $url, array $headers, ?string $body, int $defPort): array
{
    $u = parse_url($url);
    if (!is_array($u) || !isset($u['host'])) {
        throw new FetchError("Invalid URL: $url", 0);
    }
    $host = (string)$u['host'];
    $port = (int)($u['port'] ?? $defPort);
    $path = ($u['path'] ?? '/') . (isset($u['query']) ? '?' . $u['query'] : '');
    $req = "$method $path HTTP/1.0\r\nHost: $host" . ($port !== $defPort ? ":$port" : '') . "\r\nConnection: close\r\n";
    foreach ($headers as $k => $v) {
        $req .= "$k: $v\r\n";
    }
    if ($body !== null) {
        $req .= 'Content-Length: ' . strlen($body) . "\r\n";
    }
    return [$host, $port, $req . "\r\n" . ($body ?? '')];
}

/** raw response -> [status, headers, body] */
function __fetch_parse(string $raw, string $url): array
{
    $p = strpos($raw, "\r\n\r\n");
    if ($p === false) {
        throw new FetchError("Invalid response: $url", 0);
    }
    $lines = explode("\r\n", substr($raw, 0, $p));
    $status = preg_match('#^HTTP/\S+\s+(\d+)#', $lines[0], $m) ? (int)$m[1] : 0;
    $hd = [];
    foreach (array_slice($lines, 1) as $l) {
        $c = strpos($l, ':');
        if ($c !== false) {
            $hd[strtolower(trim(substr($l, 0, $c)))] = trim(substr($l, $c + 1));
        }
    }
    $b = substr($raw, $p + 4);
    if (strtolower($hd['transfer-encoding'] ?? '') === 'chunked') {
        $out = '';
        $i = 0;
        while (($nl = strpos($b, "\r\n", $i)) !== false) {
            $n = hexdec(trim(substr($b, $i, $nl - $i)));
            if ($n <= 0) {
                break;
            }
            $out .= substr($b, $nl + 2, $n);
            $i = $nl + 2 + $n + 2;
        }
        $b = $out;
    }
    return [$status, $hd, $b];
}

/** plain HTTP/1.0 request over a socket (for http://, on all platforms) */
function __fetch_sock(string $method, string $url, array $headers, ?string $body, float $timeout): array
{
    [$host, $port, $req] = __fetch_build($method, $url, $headers, $body, 80);
    $en = 0;
    $es = '';
    $s = @stream_socket_client("tcp://$host:$port", $en, $es, $timeout);
    if (!$s) {
        throw new FetchError("Cannot connect: $host:$port" . ($es !== '' ? " ($es)" : ''), 0);
    }
    fwrite($s, $req);
    $raw = '';
    while (!feof($s)) {
        $chunk = fread($s, 65536);
        if ($chunk === false || $chunk === '') {
            break;
        }
        $raw .= $chunk;
    }
    fclose($s);
    return __fetch_parse($raw, $url);
}
