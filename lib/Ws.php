<?php
// phpn: WebSocket client — ws('ws://127.0.0.1:8080/live')->on(fn ($message) => ...)->send(['type' => 'hello'])
// Non-blocking: polled every frame in a UI app; reconnects automatically when dropped.

namespace Phpn\Net;

final class Ws
{
    /** @var list<\Closure> */
    private array $handlers = [];
    private array $onOpen = [];
    private mixed $sock = null;
    private string $buf = '';
    private bool $handshake = false;
    private float $retryAt = 0;
    private array $outbox = [];
    public bool $connected = false;
    /** reconnect interval (seconds); 0 — never reconnect */
    public float $retry = 2.0;
    public string $error = '';
    private static array $all = [];
    private static bool $registered = false;

    public function __construct(public string $url, public bool $json = true)
    {
        self::$all[] = $this;
        if (!self::$registered) {
            self::$registered = true;
            \PhpnLoop::$tasks[] = fn (): bool => Ws::pollAll();
        }
    }

    /** on message: an array for JSON, otherwise text */
    public function on(\Closure $fn): Ws
    {
        $this->handlers[] = $fn;
        return $this;
    }

    /** on connect (also on reconnect) */
    public function onOpen(\Closure $fn): Ws
    {
        $this->onOpen[] = $fn;
        return $this;
    }

    /** send: queued while not connected */
    public function send(mixed $data): Ws
    {
        $s = is_string($data) ? $data : json_encode($data, JSON_UNESCAPED_UNICODE);
        if ($this->connected) {
            $this->sendText($s);
        } else {
            $this->outbox[] = $s;
        }
        return $this;
    }

    public function close(): void
    {
        if ($this->sock !== null) {
            if (__net_web()) {
                __ws_op('close', $this->sock);
            } else {
                @fwrite($this->sock, self::frame(8, chr(3) . chr(232)));
                @fclose($this->sock);
            }
        }
        $this->sock = null;
        $this->connected = false;
        $this->retry = 0;
        $this->retryAt = PHP_FLOAT_MAX; // closed for good: poll() does not connect again
    }

    public static function pollAll(): bool
    {
        $changed = false;
        foreach (self::$all as $w) {
            if ($w->poll()) {
                $changed = true;
            }
        }
        return $changed;
    }

    /** wait for messages for $sec seconds (for programs without a UI) */
    public function wait(float $sec): void
    {
        $end = microtime(true) + $sec;
        while (microtime(true) < $end) {
            if (!$this->poll()) {
                if (__net_web()) {
                    __ws_op('sleep', 5); // yield to the browser so the WebSocket events arrive
                } else {
                    usleep(5000);
                }
            }
        }
    }

    /** non-blocking: connect, read, dispatch messages; true — something changed */
    public function poll(): bool
    {
        if ($this->sock === null) {
            if ($this->retryAt > 0 && ($this->retry <= 0 || microtime(true) < $this->retryAt)) {
                return false;
            }
            return $this->connect();
        }
        if (__net_web()) {
            return $this->pollWeb();
        }
        $changed = false;
        $r = [$this->sock];
        $w = null;
        $e = null;
        while (@stream_select($r, $w, $e, 0, 0) > 0) {
            $chunk = @fread($this->sock, 65536);
            if ($chunk === false || $chunk === '') {
                $this->lost('connection lost');
                return true;
            }
            $this->buf .= $chunk;
            $r = [$this->sock];
        }
        if (!$this->handshake) {
            $p = strpos($this->buf, "\r\n\r\n");
            if ($p === false) {
                return false;
            }
            if (!preg_match('#^HTTP/1\.1 101#', $this->buf)) {
                $this->lost('handshake rejected');
                return true;
            }
            $this->buf = substr($this->buf, $p + 4);
            $this->opened();
            $changed = true;
        }
        while (($m = $this->nextFrame()) !== null) {
            [$op, $payload] = $m;
            if ($op === 8) {
                $this->lost('closed by server');
                return true;
            }
            if ($op === 9) {
                $this->write(self::frame(10, $payload));
                continue;
            }
            if ($op === 1 || $op === 2) {
                $this->dispatch($payload, $op === 1);
                $changed = true;
            }
        }
        return $changed;
    }

    /** web target: the browser WebSocket's queued events (open, message, error, close) */
    private function pollWeb(): bool
    {
        $changed = false;
        foreach (__ws_op('poll', $this->sock) as $ev) {
            [$type, $data] = $ev;
            if ($type === 1) {
                $this->opened();
                if ($this->sock === null) {
                    return true;
                }
            } elseif ($type === 2 || $type === 3) {
                $this->dispatch($data, $type === 2);
            } else {
                // error/close: before the handshake it is a failed connection
                $this->lost($this->handshake ? ($type === 4 ? 'connection lost' : $data) : "cannot connect: {$this->url}");
                return true;
            }
            $changed = true;
        }
        return $changed;
    }

    private function opened(): void
    {
        $this->handshake = true;
        $this->connected = true;
        $this->error = '';
        foreach ($this->onOpen as $f) {
            $f($this);
        }
        foreach ($this->outbox as $m) {
            $this->sendText($m);
        }
        $this->outbox = [];
    }

    private function dispatch(string $payload, bool $text): void
    {
        $v = $payload;
        if ($this->json && $text) {
            $d = json_decode($payload, true);
            if ($d !== null || $payload === 'null') {
                $v = $d;
            }
        }
        foreach ($this->handlers as $h) {
            $h($v);
        }
    }

    private function sendText(string $s): void
    {
        if (__net_web()) {
            if ($this->sock === null || !__ws_op('send', $this->sock, $s)) {
                $this->lost('write failed');
            }
            return;
        }
        $this->write(self::frame(1, $s));
    }

    private function connect(): bool
    {
        $u = parse_url($this->url);
        if (__net_web() && is_array($u) && in_array($u['scheme'] ?? '', ['ws', 'wss'], true)) {
            // the browser WebSocket (wss:// too); the result arrives as an event in poll()
            $id = (int)__ws_op('open', 0, $this->url);
            if ($id <= 0) {
                $this->lost("cannot connect: {$this->url}");
                return false;
            }
            $this->sock = $id;
            $this->handshake = false;
            return false;
        }
        if (!is_array($u) || !isset($u['host']) || ($u['scheme'] ?? '') !== 'ws') {
            $this->error = "only ws:// is supported: {$this->url}";
            $this->retryAt = PHP_FLOAT_MAX;
            return false;
        }
        $host = (string)$u['host'];
        $port = (int)($u['port'] ?? 80);
        $path = ($u['path'] ?? '/') . (isset($u['query']) ? '?' . $u['query'] : '');
        $en = 0;
        $es = '';
        $s = @stream_socket_client("tcp://$host:$port", $en, $es, 3.0);
        if (!$s) {
            $this->lost("cannot connect: $host:$port");
            return false;
        }
        $key = base64_encode(random_bytes(16));
        fwrite($s, "GET $path HTTP/1.1\r\nHost: $host:$port\r\nUpgrade: websocket\r\nConnection: Upgrade\r\n"
            . "Sec-WebSocket-Key: $key\r\nSec-WebSocket-Version: 13\r\n\r\n");
        $this->sock = $s;
        $this->buf = '';
        $this->handshake = false;
        return false;
    }

    private function lost(string $why): void
    {
        if ($this->sock !== null) {
            if (__net_web()) {
                __ws_op('close', $this->sock);
            } else {
                @fclose($this->sock);
            }
        }
        $this->sock = null;
        $this->error = $why;
        $this->connected = false;
        $this->handshake = false;
        $this->retryAt = microtime(true) + max(0.1, $this->retry);
    }

    private function write(string $bytes): void
    {
        if ($this->sock !== null && @fwrite($this->sock, $bytes) === false) {
            $this->lost('write failed');
        }
    }

    /** one complete frame from the buffer: [opcode, payload] */
    private function nextFrame(): ?array
    {
        $b = $this->buf;
        $n = strlen($b);
        if ($n < 2) {
            return null;
        }
        $op = ord($b[0]) & 0x0F;
        $len = ord($b[1]) & 0x7F;
        $off = 2;
        if ($len === 126) {
            if ($n < 4) {
                return null;
            }
            $len = (ord($b[2]) << 8) | ord($b[3]);
            $off = 4;
        } elseif ($len === 127) {
            if ($n < 10) {
                return null;
            }
            $len = 0;
            for ($i = 2; $i < 10; $i++) {
                $len = ($len << 8) | ord($b[$i]);
            }
            $off = 10;
        }
        if ($n < $off + $len) {
            return null;
        }
        $this->buf = (string)substr($b, $off + $len);
        return [$op, (string)substr($b, $off, $len)];
    }

    /** client frame (masked) */
    public static function frame(int $op, string $payload): string
    {
        $len = strlen($payload);
        $h = chr(0x80 | $op);
        if ($len < 126) {
            $h .= chr(0x80 | $len);
        } elseif ($len < 65536) {
            $h .= chr(0x80 | 126) . chr($len >> 8) . chr($len & 0xFF);
        } else {
            $h .= chr(0x80 | 127);
            for ($i = 7; $i >= 0; $i--) {
                $h .= chr(($len >> ($i * 8)) & 0xFF);
            }
        }
        $mask = random_bytes(4);
        $out = '';
        for ($i = 0; $i < $len; $i++) {
            $out .= chr(ord($payload[$i]) ^ ord($mask[$i % 4]));
        }
        return $h . $mask . $out;
    }
}
