<?php
// phpn: PHP'da yozilgan kichik HTTP/1.1 server (socketlar ustida, bitta oqimda).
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
        if (str_contains($type, 'json')) {
            $data = $this->json();
            return is_array($data) && array_key_exists($key, $data) ? $data[$key] : $default;
        }
        parse_str($this->body, $form);
        return $form[$key] ?? $default;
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

    public function toHttp(): string
    {
        $reason = self::REASONS[$this->status] ?? 'Status';
        $h = "HTTP/1.1 {$this->status} $reason\r\n";
        $headers = $this->headers + ['Content-Length' => (string)strlen($this->body), 'Connection' => 'close', 'Server' => 'phpn'];
        foreach ($headers as $k => $v) {
            $h .= "$k: $v\r\n";
        }
        return $h . "\r\n" . $this->body;
    }
}

final class HttpError extends \RuntimeException
{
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
            return Response::json(['xato' => $e->getMessage()], $e->getCode() ?: 400);
        } catch (\Throwable $e) {
            fwrite(STDERR, get_class($e) . ': ' . $e->getMessage() . "\n" . $e->getTraceAsString() . "\n");
            return Response::json(['xato' => 'Server ichki xatosi'], 500);
        }
    }

    private static function toResponse(mixed $r): Response
    {
        if ($r instanceof Response) {
            return $r;
        }
        if (is_array($r) || is_object($r)) {
            return Response::json($r);
        }
        return Response::html((string)$r);
    }

    /**
     * Tinglash. $maxRequests — shuncha so'rovdan keyin to'xtash (null — cheksiz).
     * $onReady($address) — tayyor bo'lganda (masalan, port 0 bo'lsa haqiqiy manzilni bilish uchun).
     */
    public function listen(string $host = '127.0.0.1', int $port = 8080, ?int $maxRequests = null, ?callable $onReady = null): void
    {
        $server = stream_socket_server("tcp://$host:$port", $errno, $errstr);
        if ($server === false) {
            throw new \RuntimeException("Tinglab bo'lmadi $host:$port — $errstr");
        }
        $addr = stream_socket_get_name($server, false);
        if ($onReady !== null) {
            $onReady($addr);
        } elseif ($this->log) {
            fwrite(STDERR, "phpn http: http://$addr da tinglanmoqda\n");
        }
        while ($maxRequests === null || $this->served < $maxRequests) {
            $conn = @stream_socket_accept($server, -1.0, $peer);
            if ($conn === false) {
                continue;
            }
            $t0 = hrtime(true);
            stream_set_timeout($conn, 10);
            $req = self::readRequest($conn, (string)$peer);
            $res = $req === null ? Response::text("Bad Request\n", 400) : $this->handle($req);
            $out = $res->toHttp();
            if ($req !== null && $req->method === 'HEAD') {
                $out = substr($out, 0, strpos($out, "\r\n\r\n") + 4);
            }
            @fwrite($conn, $out);
            fclose($conn);
            $this->served++;
            if ($this->log) {
                $ms = number_format((hrtime(true) - $t0) / 1e6, 2);
                fwrite(STDERR, sprintf("%s %s %d %sms\n", $req?->method ?? '-', $req?->path ?? '-', $res->status, $ms));
            }
        }
        fclose($server);
    }

    private static function readRequest($conn, string $peer): ?Request
    {
        $line = fgets($conn);
        if ($line === false || !preg_match('#^([A-Z]+) (\S+) HTTP/1\.[01]\r?\n$#', $line, $m)) {
            return null;
        }
        $headers = [];
        while (($h = fgets($conn)) !== false) {
            $h = rtrim($h, "\r\n");
            if ($h === '') {
                break;
            }
            $p = strpos($h, ':');
            if ($p !== false) {
                $headers[strtolower(trim(substr($h, 0, $p)))] = trim(substr($h, $p + 1));
            }
        }
        $body = '';
        $len = (int)($headers['content-length'] ?? 0);
        while (strlen($body) < $len) {
            $chunk = fread($conn, $len - strlen($body));
            if ($chunk === false || $chunk === '') {
                break;
            }
            $body .= $chunk;
        }
        $target = $m[2];
        $q = strpos($target, '?');
        $path = rawurldecode($q === false ? $target : substr($target, 0, $q));
        $query = [];
        if ($q !== false) {
            parse_str(substr($target, $q + 1), $query);
        }
        return new Request($m[1], $path, $query, $headers, $body, $peer);
    }
}
