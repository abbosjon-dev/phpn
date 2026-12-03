<?php
// phpn: PHP'da yozilgan HTTP/1.1 + WebSocket server (socketlar ustida, hodisalar sikli, ixtiyoriy ko'p jarayon).
// Foydalanish:
//   $app = new Phpn\Http\Server();
//   $app->get('/salom/{ism}', fn (Request $r) => ['salom' => $r->params['ism']]);
//   $app->listen('127.0.0.1', 8080);

namespace Phpn\Http;

final class Request
{
    /** @var array<string, string> yo'l parametrlari: /vazifa/{id} */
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

    public function json(): mixed
    {
        return json_decode($this->body, true);
    }

    /** query, form (x-www-form-urlencoded) yoki JSON tanasidan qiymat */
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

    /** Content-Type ko'rsatilmagan, lekin tana JSON ko'rinishida (curl -d '{...}') */
    private function looksJson(): bool
    {
        $b = ltrim($this->body);
        return $b !== '' && ($b[0] === '{' || $b[0] === '[') && !str_contains((string)$this->header('content-type', ''), 'multipart');
    }

    /** query satridan qiymat: $r->query('sahifa', 1) */
    public function query(string $key, mixed $default = null): mixed
    {
        return $this->query[$key] ?? $default;
    }

    /** barcha kiritilgan ma'lumotlar (query + forma/JSON tanasi) */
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
     * Tekshiruv: $r->validate(matn: 'required|max:200', tayyor: 'bool').
     * Xato bo'lsa — 422 va maydonlar bo'yicha xabarlar; aks holda tozalangan qiymatlar.
     * Qoidalar: required, string, int, float, bool, email, min:N, max:N, in:a,b,c
     */
    public function validate(...$rules): array
    {
        $in = $this->all();
        $out = [];
        $errors = [];
        foreach ($rules as $field => $spec) {
            $v = $in[$field] ?? null;
            $list = explode('|', (string)$spec);
            if ($v === null || $v === '') {
                if (in_array('required', $list, true)) {
                    $errors[$field] = "$field majburiy";
                }
                continue;
            }
            foreach ($list as $rule) {
                [$name, $arg] = str_contains($rule, ':') ? explode(':', $rule, 2) : [$rule, ''];
                $len = is_string($v) ? mb_strlen($v) : (is_numeric($v) ? (float)$v : 0);
                $err = match ($name) {
                    'int' => is_numeric($v) && (int)$v == $v ? null : "$field butun son bo'lishi kerak",
                    'float' => is_numeric($v) ? null : "$field son bo'lishi kerak",
                    'bool' => in_array($v, [true, false, 0, 1, '0', '1', 'true', 'false'], true) ? null : "$field true/false bo'lishi kerak",
                    'email' => preg_match('/^[^@\s]+@[^@\s]+\.[^@\s]+$/', (string)$v) ? null : "$field email emas",
                    'min' => $len >= (float)$arg ? null : "$field kamida $arg",
                    'max' => $len <= (float)$arg ? null : "$field ko'pi bilan $arg",
                    'in' => in_array((string)$v, explode(',', $arg), true) ? null : "$field qiymati noto'g'ri",
                    'string' => is_string($v) ? null : "$field matn bo'lishi kerak",
                    default => null,
                };
                if ($err !== null) {
                    $errors[$field] = $err;
                    break;
                }
            }
            if (!isset($errors[$field])) {
                $out[$field] = match (true) {
                    in_array('int', $list, true) => (int)$v,
                    in_array('float', $list, true) => (float)$v,
                    in_array('bool', $list, true) => in_array($v, [true, 1, '1', 'true'], true),
                    default => is_string($v) ? trim($v) : $v,
                };
            }
        }
        if ($errors) {
            $e = new HttpError("Ma'lumotlar noto'g'ri", 422);
            $e->data = ['maydonlar' => $errors];
            throw $e;
        }
        return $out;
    }
}

final class Response
{
    public const REASONS = [
        200 => 'OK', 201 => 'Created', 204 => 'No Content', 301 => 'Moved Permanently', 302 => 'Found', 304 => 'Not Modified',
        400 => 'Bad Request', 401 => 'Unauthorized', 403 => 'Forbidden', 404 => 'Not Found', 405 => 'Method Not Allowed',
        409 => 'Conflict', 422 => 'Unprocessable Content', 500 => 'Internal Server Error',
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
            $h .= "$k: $v\r\n";
        }
        return $h . "\r\n" . $this->body;
    }
}

final class HttpError extends \RuntimeException
{
    /** javobga qo'shiladigan qo'shimcha maydonlar */
    public array $data = [];
}

final class Server
{
    /** @var array<int, array{0: string, 1: string, 2: string[], 3: callable}> */
    private array $routes = [];
    /** @var callable[] */
    private array $middleware = [];
    public bool $log = true;
    public int $served = 0;

    public function get(string $pattern, callable $handler): static
    {
        return $this->route('GET', $pattern, $handler);
    }

    public function post(string $pattern, callable $handler): static
    {
        return $this->route('POST', $pattern, $handler);
    }

    public function put(string $pattern, callable $handler): static
    {
        return $this->route('PUT', $pattern, $handler);
    }

    public function delete(string $pattern, callable $handler): static
    {
        return $this->route('DELETE', $pattern, $handler);
    }

    public function patch(string $pattern, callable $handler): static
    {
        return $this->route('PATCH', $pattern, $handler);
    }

    /** /vazifa/{id} -> #^/vazifa/(?P<id>[^/]+)$# */
    public function route(string $method, string $pattern, callable $handler): static
    {
        $names = [];
        $re = preg_replace_callback('/\{(\w+)\}/', function ($m) use (&$names) {
            $names[] = $m[1];
            return '(?P<' . $m[1] . '>[^/]+)';
        }, str_replace('#', '\#', $pattern));
        $this->routes[] = [strtoupper($method), '#^' . $re . '$#', $names, $handler];
        return $this;
    }

    /** Oraliq qatlam: fn (Request $r, callable $next): Response */
    public function use(callable $mw): static
    {
        $this->middleware[] = $mw;
        return $this;
    }

    /** So'rovni qayta ishlash (tarmoqsiz ham chaqirsa bo'ladi — testlar uchun qulay) */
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
                return Response::json(['xato' => 'Metod ruxsat etilmagan'], 405)->header('Allow', implode(', ', array_unique($allowed)));
            }
            return Response::json(['xato' => 'Topilmadi', 'yol' => $req->path], 404);
        };
        $chain = $core;
        foreach (array_reverse($this->middleware) as $mw) {
            $next = $chain;
            $chain = fn (Request $r): Response => self::toResponse($mw($r, $next));
        }
        try {
            return $chain($req);
        } catch (HttpError $e) {
            return Response::json(['xato' => $e->getMessage()] + $e->data, $e->getCode() ?: 400);
        } catch (\Throwable $e) {
            fwrite(STDERR, get_class($e) . ': ' . $e->getMessage() . "\n" . $e->getTraceAsString() . "\n");
            return Response::json(['xato' => 'Server ichki xatosi'], 500);
        }
    }

    public static function toResponse(mixed $r): Response
    {
        if ($r instanceof Response) {
            return $r;
        }
        if ($r === null) {
            return Response::json(['xato' => 'Topilmadi'], 404);
        }
        if ($r === true) {
            return new Response('', 204, []);
        }
        if (is_array($r) || is_object($r)) {
            return Response::json($r);
        }
        return Response::html((string)$r);
    }

    /** @var array<string, array{0: ?callable, 1: ?callable, 2: ?callable}> WebSocket yo'llari */
    private array $wsRoutes = [];
    /** @var array<int, Conn> ochiq ulanishlar */
    private array $conns = [];
    /** @var list<array{0: float, 1: float, 2: callable}> davriy vazifalar: [keyingi vaqt, oraliq, fn] */
    private array $timers = [];
    /** ko'p jarayonli rejimda shu ishchining raqami (1..n), aks holda 0 */
    public int $worker = 0;
    /** bitta keep-alive ulanishda eng ko'p so'rov va kutish vaqti (soniya) */
    public int $keepAliveMax = 1000;
    public int $idleTimeout = 15;

    /**
     * WebSocket yo'li: $onMessage(WebSocket $ws, string $xabar), $onOpen(WebSocket $ws), $onClose(WebSocket $ws, int $kod)
     */
    public function ws(string $path, ?callable $onMessage = null, ?callable $onOpen = null, ?callable $onClose = null): static
    {
        $this->wsRoutes[$path] = [$onOpen, $onMessage, $onClose];
        return $this;
    }

    /** @return list<WebSocket> shu ishchidagi ochiq WebSocket ulanishlar (yo'l bo'yicha filtr) */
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

    /** Hammaga yuborish (shu ishchi ichida) */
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

    /** Davriy vazifa: har $seconds soniyada $fn() */
    public function every(float $seconds, callable $fn): static
    {
        $this->timers[] = [microtime(true) + $seconds, $seconds, $fn];
        return $this;
    }

    /**
     * Tinglash (hodisalar sikli: keep-alive, bir vaqtda ko'p ulanish, WebSocket).
     * $maxRequests — shuncha HTTP so'rovdan keyin to'xtash (null — cheksiz; ko'p jarayonda — har bir ishchi uchun).
     * $onReady($address) — tayyor bo'lganda. $workers > 1 — shuncha jarayon bitta portni birga tinglaydi
     * (asosiy jarayon nazoratchi: qulagan ishchini qayta ishga tushiradi, Ctrl+C da hammasini to'xtatadi).
     */
    public function listen(string $host = '127.0.0.1', int $port = 8080, ?int $maxRequests = null, ?callable $onReady = null, int $workers = 1): void
    {
        $multi = $workers > 1 && function_exists('__prefork');
        $server = $multi ? __sock_server("tcp://$host:$port", 511, true) : stream_socket_server("tcp://$host:$port", $errno, $errstr);
        if ($server === false) {
            throw new \RuntimeException("Tinglab bo'lmadi $host:$port" . ($multi ? '' : " — $errstr"));
        }
        $addr = stream_socket_get_name($server, false);
        if ($onReady !== null) {
            $onReady($addr);
        } elseif ($this->log) {
            fwrite(STDERR, "phpn http: http://$addr da tinglanmoqda" . ($workers > 1 ? " ($workers ta jarayon)" : '') . "\n");
        }
        if ($multi) {
            // har bir ishchi o'z SO_REUSEPORT socketini ochadi: yadro ulanishlarni teng taqsimlaydi
            // ("thundering herd" yo'q); nazoratchi o'zinikini ishchilar ishga tushgach yopadi
            $real = (int)substr($addr, strrpos($addr, ':') + 1);
            $bindHost = str_contains($host, ':') && !str_starts_with($host, '[') ? "[$host]" : $host;
            $this->worker = __prefork($workers, fn () => fclose($server));
            if ($this->worker === 0) {
                return; // nazoratchi: ishchilar tugadi
            }
            if (is_resource($server)) {
                fclose($server); // qayta tug'ilgan ishchida u allaqachon yopiq
            }
            $server = __sock_server("tcp://$bindHost:$real", 511, true);
            if ($server === false) {
                [, $msg] = __sock_error();
                throw new \RuntimeException("Ishchi {$this->worker}: tinglab bo'lmadi — $msg");
            }
        }
        stream_set_blocking($server, false);
        $nextId = 1;
        while ($maxRequests === null || $this->served < $maxRequests) {
            $read = ['srv' => $server];
            foreach ($this->conns as $id => $c) {
                $read[$id] = $c->sock;
            }
            $w = $e = null;
            $wait = 1.0;
            foreach ($this->timers as [$at]) {
                $wait = min($wait, max(0.0, $at - microtime(true)));
            }
            stream_select($read, $w, $e, 0, (int)($wait * 1e6));
            foreach ($read as $id => $sock) {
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
                if ($maxRequests !== null && $this->served >= $maxRequests) {
                    break;
                }
            }
            $now = microtime(true);
            foreach ($this->timers as $i => [$at, $every, $fn]) {
                if ($at <= $now) {
                    $this->timers[$i][0] = $now + $every;
                    $fn();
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
        fclose($server);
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

    /** foydalanuvchi kodidagi xato butun serverni yiqitmasin */
    private function guard(callable $fn): void
    {
        try {
            $fn();
        } catch (\Throwable $e) {
            fwrite(STDERR, get_class($e) . ': ' . $e->getMessage() . "\n" . $e->getTraceAsString() . "\n");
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
                return; // tana hali to'liq kelmadi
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
            fwrite(STDERR, ($this->worker ? "[{$this->worker}] " : '') . "WS {$req->path} ochildi ({$c->peer})\n");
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
            if ($op === 0x8) { // yopish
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

/** @internal bitta TCP ulanish holati */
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

/** WebSocket ulanishi (RFC 6455, server tomoni) */
final class WebSocket
{
    public const MAX_MESSAGE = 16777216;
    /** foydalanuvchi ma'lumotlari (masalan, ism) */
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

    /** server kadri (niqobsiz) */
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
