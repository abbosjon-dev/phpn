<?php
// phpn: HTTP/1.1 + WebSocket server written in PHP (on raw sockets, event loop, optional multi-process).
// Usage:
//   $app = new Phpn\Http\Server();
//   $app->get('/hello/{name}', fn (Request $r) => ['hello' => $r->params['name']]);
//   $app->listen('127.0.0.1', 8080);

namespace Phpn\Http;

final class Request
{
    /** @var array<string, string> route parameters: /task/{id} */
    public array $params = [];

    public function __construct(
        public string $method,
        public string $path,
        public array $query = [],
        public array $headers = [],
        public string $body = '',
        public string $remote = '',
    ) {
    }

    public function header(string $name, ?string $default = null): ?string
    {
        return $this->headers[strtolower($name)] ?? $default;
    }

    /** the token of "Authorization: Bearer <token>", or null (also: bearer() in server code and templates) */
    public function bearerToken(): ?string
    {
        $h = (string)($this->headers['authorization'] ?? '');
        return strncasecmp($h, 'Bearer ', 7) === 0 && trim(substr($h, 7)) !== '' ? trim(substr($h, 7)) : null;
    }

    public function json(): mixed
    {
        return json_decode($this->body, true);
    }

    /** value from the query, form (x-www-form-urlencoded) or JSON body */
    public function input(string $key, mixed $default = null): mixed
    {
        if (array_key_exists($key, $this->query)) {
            return $this->query[$key];
        }
        $type = (string)$this->header('content-type', '');
        if (str_contains($type, 'json') || $this->looksJson()) {
            $data = $this->json();
            return is_array($data) && array_key_exists($key, $data) ? $data[$key] : $default;
        }
        parse_str($this->body, $form);
        return $form[$key] ?? $default;
    }

    /** no Content-Type given, but the body looks like JSON (curl -d '{...}') */
    private function looksJson(): bool
    {
        $b = ltrim($this->body);
        return $b !== '' && ($b[0] === '{' || $b[0] === '[') && !str_contains((string)$this->header('content-type', ''), 'multipart');
    }

    /** value from the query string: $r->query('page', 1) */
    public function query(string $key, mixed $default = null): mixed
    {
        return $this->query[$key] ?? $default;
    }

    /** all input (query + form/JSON body) */
    public function all(): array
    {
        $type = (string)$this->header('content-type', '');
        if (str_contains($type, 'json') || $this->looksJson()) {
            $data = $this->json();
            $body = is_array($data) ? $data : [];
        } else {
            parse_str($this->body, $body);
        }
        return $body + $this->query;
    }

    /**
     * Validation: $r->validate(text: 'required|max:200', done: 'bool').
     * On failure — 422 with per-field messages; otherwise the cleaned values.
     * Rules: required, string, int, float, bool, email, min:N, max:N, in:a,b,c
     */
    public function validate(...$rules): array
    {
        [$out, $errors] = validate_rules($this->all(), $rules);
        if ($errors) {
            throw HttpError::validation($errors);
        }
        return $out;
    }
}

final class Response
{
    public const REASONS = [
        200 => 'OK', 201 => 'Created', 204 => 'No Content', 301 => 'Moved Permanently', 302 => 'Found', 304 => 'Not Modified',
        400 => 'Bad Request', 401 => 'Unauthorized', 403 => 'Forbidden', 404 => 'Not Found', 405 => 'Method Not Allowed',
        409 => 'Conflict', 419 => 'Page Expired', 422 => 'Unprocessable Content', 429 => 'Too Many Requests', 500 => 'Internal Server Error',
        503 => 'Service Unavailable',
    ];

    public function __construct(
        public string $body = '',
        public int $status = 200,
        public array $headers = ['Content-Type' => 'text/html; charset=utf-8'],
    ) {
    }

    public static function json(mixed $data, int $status = 200): self
    {
        return new self(json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n", $status,
            ['Content-Type' => 'application/json; charset=utf-8']);
    }

    public static function html(string $html, int $status = 200): self
    {
        return new self($html, $status);
    }

    public static function text(string $text, int $status = 200): self
    {
        return new self($text, $status, ['Content-Type' => 'text/plain; charset=utf-8']);
    }

    public static function redirect(string $to, int $status = 302): self
    {
        return new self('', $status, ['Location' => $to]);
    }

    public function header(string $name, string $value): static
    {
        $this->headers[$name] = $value;
        return $this;
    }

    public function toHttp(bool $keepAlive = false): string
    {
        $reason = self::REASONS[$this->status] ?? 'Status';
        $h = "HTTP/1.1 {$this->status} $reason\r\n";
        $headers = $this->headers + ['Content-Length' => (string)strlen($this->body), 'Connection' => $keepAlive ? 'keep-alive' : 'close', 'Server' => 'phpn'];
        foreach ($headers as $k => $v) {
            foreach (is_array($v) ? $v : [$v] as $one) { // several Set-Cookie headers: an array
                $h .= "$k: $one\r\n";
            }
        }
        return $h . "\r\n" . $this->body;
    }
}

final class HttpError extends \RuntimeException
{
    /** extra fields added to the response */
    public array $data = [];

    /** 422 {"error": "Validation failed", "errors": {"title": "title is required"}} — $r->validate(), models, form requests */
    public static function validation(array $errors, string $message = 'Validation failed'): self
    {
        $e = new self($message, 422);
        $e->data = ['errors' => $errors];
        return $e;
    }

    /** per-field messages of a validation error ([] for other errors) */
    public function errors(): array
    {
        return $this->data['errors'] ?? [];
    }
}

class Server
{
    /** @var array<int, array{0: string, 1: string, 2: string[], 3: callable}> */
    private array $routes = [];
    /** @var callable[] */
    private array $middleware = [];
    public bool $log = true;
    public int $served = 0;

    public function get(string $pattern, callable|array $handler): static
    {
        return $this->route('GET', $pattern, $handler);
    }

    public function post(string $pattern, callable|array $handler): static
    {
        return $this->route('POST', $pattern, $handler);
    }

    public function put(string $pattern, callable|array $handler): static
    {
        return $this->route('PUT', $pattern, $handler);
    }

    public function delete(string $pattern, callable|array $handler): static
    {
        return $this->route('DELETE', $pattern, $handler);
    }

    public function patch(string $pattern, callable|array $handler): static
    {
        return $this->route('PATCH', $pattern, $handler);
    }

    /** /task/{id} -> #^/task/(?P<id>[^/]+)$# */
    public function route(string $method, string $pattern, callable|array $handler): static
    {
        $names = [];
        $re = preg_replace_callback('/\{(\w+)\}/', function ($m) use (&$names) {
            $names[] = $m[1];
            return '(?P<' . $m[1] . '>[^/]+)';
        }, str_replace('#', '\#', $pattern));
        $this->routes[] = [strtoupper($method), '#^' . $re . '$#', $names, $this->handler($handler)];
        return $this;
    }

    /** turn a handler into a callable ([Klass::class, 'method'] — handled in Phpn\Server) */
    protected function handler(callable|array $h): callable
    {
        if (is_callable($h)) {
            return $h;
        }
        throw new \InvalidArgumentException('handler is not callable');
    }

    /** Middleware: fn (Request $r, callable $next): Response */
    public function use(callable $mw): static
    {
        $this->middleware[] = $mw;
        return $this;
    }

    /**
     * Callbacks run after user code: every HTTP request, WebSocket callback and timer (Laravel's "terminating");
     * e.g. Phpn\Broadcast sends the events broadcast() queued during the request.
     * @var list<callable>
     */
    public static array $terminating = [];

    /** runs the terminating callbacks (also called by queue workers after each job) */
    public static function terminate(): void
    {
        foreach (self::$terminating as $fn) {
            try {
                $fn();
            } catch (\Throwable $e) {
                fwrite(STDERR, get_class($e) . ': ' . $e->getMessage() . "\n");
            }
        }
    }

    /** @var list<callable(Server): void> run in each worker process when it starts listening (after the fork) */
    public array $starting = [];
    /** @var list<callable(Server): void> run in each worker process when it stops listening */
    public array $stopping = [];
    /** @var array<int, array{0: mixed, 1: callable}> extra streams in the event loop: [stream, fn(stream)] */
    private array $watched = [];

    /** call $onReadable($stream) from the event loop whenever $stream has data (e.g. a socket between worker processes) */
    public function watch(mixed $stream, callable $onReadable): static
    {
        $this->watched[] = [$stream, $onReadable];
        return $this;
    }

    /** Handle a request (can be called without the network — handy for tests) */
    public function handle(Request $req): Response
    {
        $core = function (Request $req): Response {
            $allowed = [];
            foreach ($this->routes as [$method, $re, $names, $handler]) {
                if (!preg_match($re, $req->path, $m)) {
                    continue;
                }
                if ($method !== $req->method && !($method === 'GET' && $req->method === 'HEAD')) {
                    $allowed[] = $method;
                    continue;
                }
                foreach ($names as $n) {
                    $req->params[$n] = rawurldecode($m[$n]);
                }
                return self::toResponse($handler($req));
            }
            if ($allowed) {
                return Response::json(['error' => 'Method not allowed'], 405)->header('Allow', implode(', ', array_unique($allowed)));
            }
            return Response::json(['error' => 'Not found', 'path' => $req->path], 404);
        };
        $chain = $core;
        foreach (array_reverse($this->middleware) as $mw) {
            $next = $chain;
            $chain = fn (Request $r): Response => self::toResponse($mw($r, $next));
        }
        try {
            return $chain($req);
        } catch (HttpError $e) {
            return Response::json(['error' => $e->getMessage()] + $e->data, $e->getCode() ?: 400);
        } catch (\Throwable $e) {
            fwrite(STDERR, get_class($e) . ': ' . $e->getMessage() . "\n" . $e->getTraceAsString() . "\n");
            return Response::json(['error' => 'Internal server error'], 500);
        } finally {
            if (self::$terminating) {
                self::terminate();
            }
        }
    }

    public static function toResponse(mixed $r): Response
    {
        if ($r instanceof Response) {
            return $r;
        }
        if ($r === null) {
            return Response::json(['error' => 'Not found'], 404);
        }
        if ($r === true) {
            return new Response('', 204, []);
        }
        if (is_object($r) && method_exists($r, 'toResponse')) {
            return $r->toResponse(); // e.g. an API resource
        }
        if (is_array($r) || is_object($r)) {
            return Response::json($r);
        }
        return Response::html((string)$r);
    }

    /** @var array<string, array{0: ?callable, 1: ?callable, 2: ?callable}> WebSocket routes */
    private array $wsRoutes = [];
    /** @var array<int, Conn> open connections */
    private array $conns = [];
    /** @var list<array{0: float, 1: float, 2: callable}> periodic tasks: [next run, interval, fn] */
    private array $timers = [];
    /** the port listen() is listening on (0 — not listening) */
    public int $boundPort = 0;
    /** this worker's number (1..n) in multi-process mode, otherwise 0 */
    public int $worker = 0;
    /** max requests per keep-alive connection and idle timeout (seconds) */
    public int $keepAliveMax = 1000;
    public int $idleTimeout = 15;
    /** graceful shutdown: seconds to wait for requests in progress after SIGTERM before closing them */
    public int $shutdownTimeout = 10;

    /**
     * WebSocket route: $onMessage(WebSocket $ws, string $message), $onOpen(WebSocket $ws), $onClose(WebSocket $ws, int $code)
     */
    public function ws(string $path, ?callable $onMessage = null, ?callable $onOpen = null, ?callable $onClose = null): static
    {
        $this->wsRoutes[$path] = [$onOpen, $onMessage, $onClose];
        return $this;
    }

    /** @return list<WebSocket> open WebSocket connections in this worker (optionally filtered by path) */
    public function clients(?string $path = null): array
    {
        $out = [];
        foreach ($this->conns as $c) {
            if ($c->ws !== null && $c->ws->open && ($path === null || $c->ws->request->path === $path)) {
                $out[] = $c->ws;
            }
        }
        return $out;
    }

    /** Send to everyone (within this worker) */
    public function broadcast(string $path, string $message, ?WebSocket $except = null): int
    {
        $n = 0;
        foreach ($this->clients($path) as $ws) {
            if ($ws !== $except && $ws->send($message)) {
                $n++;
            }
        }
        return $n;
    }

    /** Periodic task: $fn() every $seconds seconds */
    public function every(float $seconds, callable $fn): static
    {
        $this->timers[] = [microtime(true) + $seconds, $seconds, $fn];
        return $this;
    }

    /**
     * Listen (event loop: keep-alive, many concurrent connections, WebSocket).
     * $maxRequests — stop after this many HTTP requests (null — unlimited; in multi-process mode — per worker).
     * $onReady($address) — called when ready. $workers > 1 — that many processes share one port
     * (the main process supervises: restarts crashed workers, stops them all on Ctrl+C).
     */
    public function listen(string $host = '127.0.0.1', int $port = 8080, ?int $maxRequests = null, ?callable $onReady = null, int $workers = 1): void
    {
        $multi = $workers > 1 && function_exists('__prefork');
        // systemd socket activation (deploy:systemd .socket unit) or a reload (SIGHUP): the socket is already open as fd 3
        $inherited = __listen_fd();
        $server = $inherited !== false ? $inherited
            : ($multi ? __sock_server("tcp://$host:$port", 511, true) : stream_socket_server("tcp://$host:$port", $errno, $errstr));
        if ($server === false) {
            throw new \RuntimeException("Cannot listen on $host:$port" . ($multi ? '' : " — $errstr"));
        }
        $addr = stream_socket_get_name($server, false);
        $this->boundPort = (int)substr((string)$addr, (int)strrpos((string)$addr, ':') + 1);
        if ($onReady !== null) {
            $onReady($addr);
        } elseif ($this->log) {
            fwrite(STDERR, "phpn http: listening on http://$addr" . ($workers > 1 ? " ($workers processes)" : '') . "\n");
        }
        if ($multi) {
            // each worker accepts on its own SO_REUSEPORT socket: the kernel balances connections evenly
            // (no "thundering herd"). All of them are opened here, before forking, and worker i keeps the i-th:
            // the kernel queues a connection on any socket of the group from the moment it listens, so a socket
            // closed with connections in its queue resets them — every socket must stay open in the worker that
            // accepts from it. (Opening them in the workers and closing the supervisor's lost the connections
            // that arrived in between.)
            $real = (int)substr($addr, strrpos($addr, ':') + 1);
            $bindHost = str_contains($host, ':') && !str_starts_with($host, '[') ? "[$host]" : $host;
            $socks = [$server];
            // (an inherited socket: the workers share its queue; Windows: no fork, one process keeps $server)
            if ($inherited === false && PHP_OS_FAMILY !== 'Windows') {
                for ($i = 1; $i < $workers; $i++) {
                    $s = __sock_server("tcp://$bindHost:$real", 511, true);
                    if ($s === false) {
                        [, $msg] = __sock_error();
                        throw new \RuntimeException("Cannot listen on $host:$real — $msg");
                    }
                    $socks[] = $s;
                }
            }
            $closeAll = function () use (&$socks): void {
                foreach ($socks as $s) {
                    if (is_resource($s)) {
                        fclose($s);
                    }
                }
            };
            $this->worker = __prefork($workers, $closeAll); // the supervisor closes its copies once they have started
            if ($this->worker === 0) {
                return; // supervisor: workers have finished
            }
            if ($this->worker < 0) { // no fork (Windows): this one process keeps the socket it opened
                $this->worker = 0;
                $multi = false;
            } elseif ($inherited === false) {
                $server = $socks[$this->worker - 1];
                unset($socks[$this->worker - 1]);
                $closeAll(); // the other workers' sockets (already closed in a respawned worker)
            }
            if ($multi && $inherited === false && !is_resource($server)) {
                // a respawned worker: the supervisor closed its copy of the dead worker's socket — open a new one
                $server = __sock_server("tcp://$bindHost:$real", 511, true);
                if ($server === false) {
                    [, $msg] = __sock_error();
                    throw new \RuntimeException("Worker {$this->worker}: cannot listen — $msg");
                }
            }
        }
        stream_set_blocking($server, false);
        foreach ($this->starting as $fn) {
            $fn($this);
        }
        // graceful shutdown: SIGTERM/SIGINT stop accepting, finish the requests in progress, then return;
        // SIGHUP (single process) also hands the socket to a fresh copy of the program (zero-downtime reload)
        __sig_watch();
        $stopAt = null;
        $reload = false;
        $accepting = true;
        $nextId = 1;
        while ($maxRequests === null || $this->served < $maxRequests) {
            if (($sig = __sig_take()) !== 0) {
                if ($stopAt !== null) {
                    break; // second signal: stop now
                }
                $reload = $sig === 1 && !$multi;
                $stopAt = microtime(true) + $this->shutdownTimeout;
                $accepting = false;
                if ($this->log) {
                    fwrite(STDERR, 'phpn http: ' . ($reload ? 'reloading' : 'shutting down') . ', finishing '
                        . count($this->conns) . " connection(s)\n");
                }
                foreach ($this->conns as $c) {
                    if ($c->ws !== null) {
                        $this->drop($c, 1001);
                    }
                }
            }
            if ($stopAt !== null && (!$this->conns || microtime(true) >= $stopAt)) {
                break;
            }
            $read = $accepting ? ['srv' => $server] : [];
            foreach ($this->conns as $id => $c) {
                $read[$id] = $c->sock;
            }
            foreach ($this->watched as $i => [$stream]) {
                $read["w$i"] = $stream;
            }
            $w = $e = null;
            $wait = 1.0;
            foreach ($this->timers as [$at]) {
                $wait = min($wait, max(0.0, $at - microtime(true)));
            }
            if ($stopAt !== null) {
                $wait = min($wait, 0.05);
            }
            stream_select($read, $w, $e, 0, (int)($wait * 1e6));
            if ($stopAt !== null && microtime(true) > $stopAt - $this->shutdownTimeout + 0.25) {
                foreach ($this->conns as $id => $c) {
                    if ($c->buf === '' && !isset($read[$id])) {
                        $this->drop($c, 1001); // idle keep-alive connection: no request arrived in time
                    }
                }
            }
            foreach ($read as $id => $sock) {
                if (is_string($id) && $id !== 'srv') {
                    [$stream, $fn] = $this->watched[(int)substr($id, 1)];
                    $this->guard(fn () => $fn($stream));
                    continue;
                }
                if ($id === 'srv') {
                    $c = @stream_socket_accept($server, 0, $peer);
                    if ($c !== false) {
                        $this->conns[$nextId] = new Conn($nextId, $c, (string)$peer);
                        $nextId++;
                    }
                    continue;
                }
                $conn = $this->conns[$id] ?? null;
                if ($conn === null) {
                    continue;
                }
                $data = fread($sock, 65536);
                if ($data === false || $data === '') {
                    $this->drop($conn, 1006);
                    continue;
                }
                $conn->buf .= $data;
                $conn->last = time();
                $conn->ws === null ? $this->processHttp($conn) : $this->processWs($conn);
                if ($stopAt !== null && $conn->buf === '') {
                    $this->drop($conn, 1001); // shutting down: no more keep-alive requests
                }
                if ($maxRequests !== null && $this->served >= $maxRequests) {
                    break;
                }
            }
            $now = microtime(true);
            foreach ($this->timers as $i => [$at, $every, $fn]) {
                if ($at <= $now) {
                    $this->timers[$i][0] = $now + $every;
                    $this->guard($fn);
                }
            }
            $t = time();
            foreach ($this->conns as $c) {
                if ($c->ws === null && $t - $c->last > $this->idleTimeout) {
                    $this->drop($c, 1001);
                }
            }
        }
        foreach ($this->conns as $c) {
            $this->drop($c, 1001);
        }
        foreach ($this->stopping as $fn) {
            $this->guard(fn () => $fn($this));
        }
        if ($reload && !__listen_reexec($server)) {
            fwrite(STDERR, "phpn http: reload failed (exec), stopping\n");
        }
        fclose($server);
        if ($stopAt !== null && $this->log) {
            fwrite(STDERR, "phpn http: stopped\n");
        }
        if ($stopAt !== null && $this->worker > 0) {
            exit(0); // a worker stopped by its supervisor does not go on into the rest of the script
        }
    }

    private function drop(Conn $c, int $code): void
    {
        if (!isset($this->conns[$c->id])) {
            return;
        }
        unset($this->conns[$c->id]);
        if ($c->ws !== null) {
            $c->ws->open = false;
            $cb = $this->wsRoutes[$c->ws->request->path][2] ?? null;
            if ($cb !== null) {
                $this->guard(fn () => $cb($c->ws, $c->ws->closeCode ?? $code));
            }
        }
        @fclose($c->sock);
    }

    /** an error in user code must not bring down the whole server */
    private function guard(callable $fn): void
    {
        try {
            $fn();
        } catch (\Throwable $e) {
            fwrite(STDERR, get_class($e) . ': ' . $e->getMessage() . "\n" . $e->getTraceAsString() . "\n");
        }
        if (self::$terminating) {
            self::terminate();
        }
    }

    private function processHttp(Conn $c): void
    {
        while (($end = strpos($c->buf, "\r\n\r\n")) !== false) {
            $head = substr($c->buf, 0, $end);
            $lines = explode("\r\n", $head);
            if (!preg_match('#^([A-Z]+) (\S+) HTTP/1\.([01])$#', $lines[0], $m)) {
                @fwrite($c->sock, Response::text("Bad Request\n", 400)->toHttp(false));
                $this->drop($c, 1002);
                return;
            }
            $headers = [];
            for ($i = 1; $i < count($lines); $i++) {
                $p = strpos($lines[$i], ':');
                if ($p !== false) {
                    $headers[strtolower(trim(substr($lines[$i], 0, $p)))] = trim(substr($lines[$i], $p + 1));
                }
            }
            $len = (int)($headers['content-length'] ?? 0);
            if (strlen($c->buf) < $end + 4 + $len) {
                return; // body not fully received yet
            }
            $body = substr($c->buf, $end + 4, $len);
            $c->buf = (string)substr($c->buf, $end + 4 + $len);
            $t0 = hrtime(true);
            $target = $m[2];
            $q = strpos($target, '?');
            $path = rawurldecode($q === false ? $target : substr($target, 0, $q));
            $query = [];
            if ($q !== false) {
                parse_str(substr($target, $q + 1), $query);
            }
            $req = new Request($m[1], $path, $query, $headers, $body, $c->peer);
            $conn = strtolower($headers['connection'] ?? '');
            if (str_contains($conn, 'upgrade') && strtolower($headers['upgrade'] ?? '') === 'websocket' && isset($this->wsRoutes[$path])) {
                $this->upgrade($c, $req);
                return;
            }
            $res = $this->handle($req);
            $c->requests++;
            $keep = ($m[3] === '1' ? $conn !== 'close' : $conn === 'keep-alive') && $c->requests < $this->keepAliveMax;
            $out = $res->toHttp($keep);
            if ($req->method === 'HEAD') {
                $out = substr($out, 0, strpos($out, "\r\n\r\n") + 4);
            }
            @fwrite($c->sock, $out);
            $this->served++;
            if ($this->log) {
                $ms = number_format((hrtime(true) - $t0) / 1e6, 2);
                fwrite(STDERR, sprintf("%s%s %s %d %sms\n", $this->worker ? "[{$this->worker}] " : '', $req->method, $req->path, $res->status, $ms));
            }
            if (!$keep) {
                $this->drop($c, 1000);
                return;
            }
        }
        if (strlen($c->buf) > 65536) {
            @fwrite($c->sock, Response::text("Request Header Fields Too Large\n", 431)->toHttp(false));
            $this->drop($c, 1009);
        }
    }

    private function upgrade(Conn $c, Request $req): void
    {
        $key = $req->header('sec-websocket-key', '');
        if ($key === '' || $req->header('sec-websocket-version') !== '13') {
            @fwrite($c->sock, Response::text("Bad WebSocket handshake\n", 400)->toHttp(false));
            $this->drop($c, 1002);
            return;
        }
        $accept = base64_encode(sha1($key . '258EAFA5-E914-47DA-95CA-C5AB0DC85B11', true));
        @fwrite($c->sock, "HTTP/1.1 101 Switching Protocols\r\nUpgrade: websocket\r\nConnection: Upgrade\r\nSec-WebSocket-Accept: $accept\r\n\r\n");
        $c->ws = new WebSocket($c->id, $req, $c->sock);
        if ($this->log) {
            fwrite(STDERR, ($this->worker ? "[{$this->worker}] " : '') . "WS {$req->path} opened ({$c->peer})\n");
        }
        $cb = $this->wsRoutes[$req->path][0] ?? null;
        if ($cb !== null) {
            $this->guard(fn () => $cb($c->ws));
        }
        if ($c->buf !== '') {
            $this->processWs($c);
        }
    }

    private function processWs(Conn $c): void
    {
        $ws = $c->ws;
        while ($ws->open) {
            $b = $c->buf;
            $n = strlen($b);
            if ($n < 2) {
                return;
            }
            $b0 = ord($b[0]);
            $b1 = ord($b[1]);
            $len = $b1 & 0x7F;
            $off = 2;
            if ($len === 126) {
                if ($n < 4) {
                    return;
                }
                $len = (ord($b[2]) << 8) | ord($b[3]);
                $off = 4;
            } elseif ($len === 127) {
                if ($n < 10) {
                    return;
                }
                $len = 0;
                for ($i = 2; $i < 10; $i++) {
                    $len = ($len << 8) | ord($b[$i]);
                }
                $off = 10;
            }
            if ($len > WebSocket::MAX_MESSAGE || $len < 0) {
                $ws->close(1009, 'Message too big');
                break;
            }
            $mask = '';
            if ($b1 & 0x80) {
                if ($n < $off + 4) {
                    return;
                }
                $mask = substr($b, $off, 4);
                $off += 4;
            }
            if ($n < $off + $len) {
                return;
            }
            $payload = substr($b, $off, $len);
            if ($mask !== '') {
                $payload = __ws_unmask($payload, $mask);
            }
            $c->buf = (string)substr($b, $off + $len);
            $fin = ($b0 & 0x80) !== 0;
            $op = $b0 & 0x0F;
            if ($op === 0x8) { // close
                $code = strlen($payload) >= 2 ? (ord($payload[0]) << 8) | ord($payload[1]) : 1005;
                $ws->closeCode = $code;
                $ws->close($code === 1005 ? 1000 : $code);
                break;
            }
            if ($op === 0x9) { // ping -> pong
                $ws->raw(WebSocket::frame(0xA, $payload));
                continue;
            }
            if ($op === 0xA) {
                continue;
            }
            if ($op === 0x0) {
                $ws->fragment .= $payload;
            } else {
                $ws->fragment = $payload;
                $ws->binary = $op === 0x2;
            }
            if (strlen($ws->fragment) > WebSocket::MAX_MESSAGE) {
                $ws->close(1009, 'Message too big');
                break;
            }
            if ($fin) {
                $msg = $ws->fragment;
                $ws->fragment = '';
                $cb = $this->wsRoutes[$ws->request->path][1] ?? null;
                if ($cb !== null) {
                    $this->guard(fn () => $cb($ws, $msg));
                }
            }
        }
        if (!$ws->open) {
            $this->drop($c, $ws->closeCode ?? 1000);
        }
    }
}

/** @internal state of a single TCP connection */
final class Conn
{
    public string $buf = '';
    public int $last;
    public int $requests = 0;
    public ?WebSocket $ws = null;

    public function __construct(public int $id, public mixed $sock, public string $peer)
    {
        $this->last = time();
    }
}

/** WebSocket connection (RFC 6455, server side) */
final class WebSocket
{
    public const MAX_MESSAGE = 16777216;
    /** user data (e.g. a name) */
    public array $data = [];
    public bool $open = true;
    public ?int $closeCode = null;
    /** @internal */ public string $fragment = '';
    /** @internal */ public bool $binary = false;

    public function __construct(public int $id, public Request $request, private mixed $sock)
    {
    }

    public function send(string $message, bool $binary = false): bool
    {
        return $this->open && $this->raw(self::frame($binary ? 0x2 : 0x1, $message));
    }

    public function close(int $code = 1000, string $reason = ''): void
    {
        if ($this->open) {
            $this->raw(self::frame(0x8, chr($code >> 8) . chr($code & 0xFF) . $reason));
            $this->open = false;
            $this->closeCode ??= $code;
        }
    }

    /** @internal */
    public function raw(string $bytes): bool
    {
        return @fwrite($this->sock, $bytes) === strlen($bytes);
    }

    /** server frame (unmasked) */
    public static function frame(int $op, string $payload): string
    {
        $len = strlen($payload);
        $h = chr(0x80 | $op);
        if ($len < 126) {
            $h .= chr($len);
        } elseif ($len < 65536) {
            $h .= chr(126) . chr($len >> 8) . chr($len & 0xFF);
        } else {
            $h .= chr(127);
            for ($i = 7; $i >= 0; $i--) {
                $h .= chr(($len >> (8 * $i)) & 0xFF);
            }
        }
        return $h . $payload;
    }
}
