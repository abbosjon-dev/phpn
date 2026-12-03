<?php
// phpn: HTTP klient — http('https://api.example.com')->get('/vazifalar', cache: true)
// JSON avtomatik; xato javoblar FetchError bo'lib otiladi; cache: true — tarmoq yo'q bo'lsa oxirgi javob qaytadi.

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

    /** JSON bo'lsa — massiv, aks holda matn */
    public function data(): mixed
    {
        if ($this->status === 204 || $this->body === '') {
            return null;
        }
        return $this->isJson() ? json_decode($this->body, true) : $this->body;
    }
}

/** HTTP xatosi: status 0 — tarmoq yo'q; 422 bo'lsa $e->fields() — maydon xatolari */
final class FetchError extends \RuntimeException
{
    public function __construct(string $message, public int $status = 0, public mixed $data = null)
    {
        parent::__construct($message, $status);
    }

    public function offline(): bool { return $this->status === 0; }

    /** server validatsiya xatolari: ['nom' => 'nom majburiy'] */
    public function fields(): array
    {
        return is_array($this->data) ? (array)($this->data['maydonlar'] ?? $this->data['errors'] ?? []) : [];
    }
}

final class Client
{
    /** oxirgi so'rov keshdan qaytdimi (tarmoq yo'q edi) */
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

    /** queue: true — tarmoq yo'q bo'lsa so'rov navbatga yoziladi (null qaytadi), keyin flush() yuboradi */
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

    /** oxirgi yozish navbatga tushdimi */
    public bool $queued = false;
    /** flush() paytida server rad etgan so'rovlar: [[metod, yo'l, data, xato], ...] */
    public array $failed = [];
    private bool $flushing = false;

    private function write(string $method, string $path, mixed $data, bool $queue): mixed
    {
        $this->queued = false;
        if ($queue && $this->pending() > 0 && $this->flush() === -1) {
            // navbatdagilar hali yuborilmadi — tartib buzilmasin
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
        return dirname($this->cachePath('')) . '/navbat-' . md5($this->base) . '.json';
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

    /** navbatdagi so'rovlar soni */
    public function pending(): int
    {
        return count($this->queue());
    }

    /** navbatni yuborish: yuborilganlar soni, tarmoq hali yo'q bo'lsa -1 */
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

    /** xom so'rov: Reply qaytaradi, xato statusda otmaydi */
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
        if ($st === 0) {
            if ($cache && ($c = $this->cacheRead($url)) !== null) {
                $this->offline = true;
                return $c;
            }
            throw new FetchError($err !== '' ? $err : "Tarmoq xatosi: $url", 0);
        }
        $r = new Reply($st, $hd, $b);
        $d = $r->data();
        if (!$r->ok()) {
            $msg = is_array($d) ? (string)($d['xato'] ?? $d['error'] ?? $d['message'] ?? "HTTP $st") : "HTTP $st";
            throw new FetchError($msg, $st, $d);
        }
        if ($cache) {
            $this->cacheWrite($url, $d);
        }
        return $d;
    }

    private function cachePath(string $url): string
    {
        $dir = $this->cacheDir ?? ((getenv('PHPN_CACHE_DIR') ?: sys_get_temp_dir() . '/phpn-cache'));
        if (!is_dir($dir)) {
            @mkdir($dir, 0777, true);
        }
        return $dir . '/' . md5($url) . '.json';
    }

    private function cacheWrite(string $url, mixed $data): void
    {
        @file_put_contents($this->cachePath($url), json_encode(['url' => $url, 'vaqt' => time(), 'data' => $data], JSON_UNESCAPED_UNICODE));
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

    /** kesh vaqti (unix) yoki null */
    public function cachedAt(string $path, array $query = []): ?int
    {
        $p = $this->cachePath($this->url($path, $query));
        return is_file($p) ? (int)(json_decode((string)file_get_contents($p), true)['vaqt'] ?? 0) : null;
    }
}

/** HTTP/1.0 so'rov matni va [host, port] */
function __fetch_build(string $method, string $url, array $headers, ?string $body, int $defPort): array
{
    $u = parse_url($url);
    if (!is_array($u) || !isset($u['host'])) {
        throw new FetchError("Noto'g'ri URL: $url", 0);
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

/** xom javob -> [status, sarlavhalar, tana] */
function __fetch_parse(string $raw, string $url): array
{
    $p = strpos($raw, "\r\n\r\n");
    if ($p === false) {
        throw new FetchError("Javob noto'g'ri: $url", 0);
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

/** socket orqali oddiy HTTP/1.0 so'rov (http:// uchun, barcha platformalarda) */
function __fetch_sock(string $method, string $url, array $headers, ?string $body, float $timeout): array
{
    [$host, $port, $req] = __fetch_build($method, $url, $headers, $body, 80);
    $en = 0;
    $es = '';
    $s = @stream_socket_client("tcp://$host:$port", $en, $es, $timeout);
    if (!$s) {
        throw new FetchError("Ulanib bo'lmadi: $host:$port" . ($es !== '' ? " ($es)" : ''), 0);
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
