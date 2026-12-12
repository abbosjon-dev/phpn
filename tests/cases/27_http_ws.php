<?php
// phpn-test: native-only (fork + TCP). Expected output: 27_http_ws.expected
// HTTP keep-alive, POST/HEAD/404, WebSocket (echo, ping, broadcast, close) and multi-process mode.

use Phpn\Http\Request;
use Phpn\Http\Server;
use Phpn\Http\WebSocket;

// The servers listen on a port the kernel picks (port 0) and report it through a file: a port derived from the pid
// could already be taken (another test, or a client's ephemeral port) or, in multi-process mode (SO_REUSEPORT), be
// silently shared with an unrelated server.
$portFile = tempnam(sys_get_temp_dir(), 'phpn27');

/** writes the server's port for the parent (called by listen() once the socket is bound) */
function reportPort(string $file): \Closure
{
    return function (string $addr) use ($file): void {
        file_put_contents($file, substr($addr, strrpos($addr, ':') + 1) . "\n");
    };
}

/** waits for the port written by reportPort() */
function awaitPort(string $file): int
{
    for ($i = 0; $i < 1000; $i++) {
        $s = (string)@file_get_contents($file);
        if (str_ends_with($s, "\n")) {
            file_put_contents($file, '');
            return (int)$s;
        }
        usleep(10000);
    }
    exit("the server did not start\n");
}

function connect(int $port)
{
    for ($i = 0; $i < 200; $i++) {
        $c = @stream_socket_client("tcp://127.0.0.1:$port", $en, $es, 1.0);
        if ($c !== false) {
            return $c;
        }
        usleep(10000);
    }
    exit("could not connect\n");
}

/** @return array{0: string, 1: array, 2: string} status line, headers, body */
function http($c, string $method, string $path, string $body = '', array $h = []): array
{
    $req = "$method $path HTTP/1.1\r\nHost: test\r\n";
    foreach ($h as $k => $v) {
        $req .= "$k: $v\r\n";
    }
    if ($body !== '') {
        $req .= 'Content-Length: ' . strlen($body) . "\r\n";
    }
    fwrite($c, $req . "\r\n" . $body);
    $status = rtrim(fgets($c));
    $headers = [];
    while (($line = rtrim(fgets($c))) !== '') {
        [$k, $v] = explode(':', $line, 2);
        $headers[strtolower($k)] = trim($v);
    }
    $len = $method === 'HEAD' ? 0 : (int)($headers['content-length'] ?? 0);
    $out = '';
    while (strlen($out) < $len) {
        $out .= fread($c, $len - strlen($out));
    }
    return [$status, $headers, $out];
}

function wsOpen(int $port, string $path)
{
    $c = connect($port);
    fwrite($c, "GET $path HTTP/1.1\r\nHost: test\r\nUpgrade: websocket\r\nConnection: Upgrade\r\n"
        . "Sec-WebSocket-Key: dGhlIHNhbXBsZSBub25jZQ==\r\nSec-WebSocket-Version: 13\r\n\r\n");
    $status = rtrim(fgets($c));
    $accept = '';
    while (($line = rtrim(fgets($c))) !== '') {
        if (stripos($line, 'Sec-WebSocket-Accept:') === 0) {
            $accept = trim(substr($line, 21));
        }
    }
    echo "$status | accept=$accept\n";
    return $c;
}

function wsSend($c, string $msg, int $op = 1): void
{
    $mask = 'k3y!';
    $len = strlen($msg);
    $f = chr(0x80 | $op);
    if ($len < 126) {
        $f .= chr(0x80 | $len);
    } else {
        $f .= chr(0x80 | 126) . chr($len >> 8) . chr($len & 255);
    }
    $f .= $mask;
    for ($i = 0; $i < $len; $i++) {
        $f .= chr(ord($msg[$i]) ^ ord($mask[$i % 4]));
    }
    fwrite($c, $f);
}

function readN($c, int $n): string
{
    $s = '';
    while (strlen($s) < $n) {
        $s .= fread($c, $n - strlen($s));
    }
    return $s;
}

/** @return array{0: int, 1: string} opcode, payload */
function wsRecv($c): array
{
    $h = readN($c, 2);
    $len = ord($h[1]) & 0x7F;
    if ($len === 126) {
        $x = readN($c, 2);
        $len = (ord($x[0]) << 8) | ord($x[1]);
    }
    return [ord($h[0]) & 0x0F, $len ? readN($c, $len) : ''];
}

// ---------- 1) single process: HTTP + WebSocket ----------
$pid = pcntl_fork();
if ($pid === 0) {
    $app = new Server();
    $app->log = false;
    $app->get('/hello/{name}', fn (Request $r) => ['hello' => $r->params['name'], 'q' => $r->query]);
    $app->post('/sum', fn (Request $r) => ['sum' => array_sum($r->json()['numbers'] ?? [])]);
    $app->ws('/chat',
        onMessage: function (WebSocket $ws, string $msg) use ($app) {
            if ($msg === 'who') {
                $ws->send('you are one of ' . count($app->clients('/chat')) . ' clients');
                return;
            }
            $app->broadcast('/chat', "[{$ws->data['name']}] $msg", $ws);
            $ws->send("ok: $msg");
        },
        onOpen: function (WebSocket $ws) {
            $ws->data['name'] = 'client' . $ws->id;
        },
        onClose: function (WebSocket $ws, int $code) {
            fwrite(STDERR, "closed $code\n");
        },
    );
    $app->listen('127.0.0.1', 0, maxRequests: 6, onReady: reportPort($portFile));
    exit(0);
}
$port = awaitPort($portFile);

$c = connect($port);
[$st, $h, $b] = http($c, 'GET', '/hello/Ali?x=1');
echo "$st | {$h['connection']} | $b\n";
[$st, $h, $b] = http($c, 'GET', '/hello/Vali'); // same connection (keep-alive)
echo "$st | {$h['connection']} | $b\n";
[$st, $h, $b] = http($c, 'POST', '/sum', json_encode(['numbers' => [1, 2, 3.5]]), ['Content-Type' => 'application/json']);
echo "$st | $b\n";
[$st, $h, $b] = http($c, 'HEAD', '/hello/Ali');
echo "$st | len={$h['content-length']} | body='" . $b . "'\n";
[$st, $h, $b] = http($c, 'GET', '/missing');
echo "$st | $b\n";

$a = wsOpen($port, '/chat');
$bb = wsOpen($port, '/chat');
wsSend($a, 'who');
[$op, $msg] = wsRecv($a);
echo "A <- $op $msg\n";
wsSend($a, 'hello everyone');
[$op, $msg] = wsRecv($bb);
echo "B <- $op $msg\n";
[$op, $msg] = wsRecv($a);
echo "A <- $op $msg\n";
wsSend($bb, str_repeat('long ', 60)); // 300 bytes — 16-bit length
[$op, $msg] = wsRecv($bb);
echo 'B <- ', $op, ' ', strlen($msg), "\n";
wsRecv($a);
wsSend($a, 'ping!', 0x9);
[$op, $msg] = wsRecv($a);
echo "A <- pong=$op $msg\n";
wsSend($a, chr(0x03) . chr(0xE8), 0x8); // close 1000
[$op, $msg] = wsRecv($a);
echo 'A <- close=', $op, ' code=', (ord($msg[0]) << 8) | ord($msg[1]), "\n";
fclose($bb);
[$st, $h, $b] = http($c, 'GET', '/hello/last', '', ['Connection' => 'close']);
echo "$st | {$h['connection']} | $b\n";
pcntl_waitpid($pid, $status);
echo 'server exited: ', pcntl_wexitstatus($status), "\n";

// ---------- 2) multi-process mode ----------
$pid = pcntl_fork();
if ($pid === 0) {
    $app = new Server();
    $app->log = false;
    $app->get('/pid', fn () => Phpn\Http\Response::text((string)getmypid()));
    $app->listen('127.0.0.1', 0, onReady: reportPort($portFile), workers: 4);
    exit(3); // the supervisor ends up here after SIGTERM
}
$port = awaitPort($portFile);
$pids = [];
$ok = 0;
for ($i = 0; $i < 40; $i++) {
    $c = connect($port);
    [$st, , $b] = http($c, 'GET', '/pid', '', ['Connection' => 'close']);
    $ok += $st === 'HTTP/1.1 200 OK';
    $pids[$b] = true;
    fclose($c);
}
echo "200 responses: $ok/40, not the server pid: ", var_export(!isset($pids[(string)$pid]), true), "\n";
posix_kill($pid, SIGTERM);
pcntl_waitpid($pid, $status);
echo 'supervisor exited: ', pcntl_wexitstatus($status), "\n";
unlink($portFile);
