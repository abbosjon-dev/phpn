<?php
// phpn-test: native-only (fork + TCP). Kutilgan natija: 27_http_ws.expected
// HTTP keep-alive, POST/HEAD/404, WebSocket (echo, ping, broadcast, yopish) va ko'p jarayonli rejim.

use Phpn\Http\Request;
use Phpn\Http\Server;
use Phpn\Http\WebSocket;

$port = 21000 + getmypid() % 20000;

function connect(int $port)
{
    for ($i = 0; $i < 200; $i++) {
        $c = @stream_socket_client("tcp://127.0.0.1:$port", $en, $es, 1.0);
        if ($c !== false) {
            return $c;
        }
        usleep(10000);
    }
    exit("ulanib bo'lmadi\n");
}

/** @return array{0: string, 1: array, 2: string} status qatori, sarlavhalar, tana */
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

// ---------- 1) bitta jarayon: HTTP + WebSocket ----------
$pid = pcntl_fork();
if ($pid === 0) {
    $app = new Server();
    $app->log = false;
    $app->get('/salom/{ism}', fn (Request $r) => ['salom' => $r->params['ism'], 'q' => $r->query]);
    $app->post('/qosh', fn (Request $r) => ['yigindi' => array_sum($r->json()['sonlar'] ?? [])]);
    $app->ws('/chat',
        onMessage: function (WebSocket $ws, string $msg) use ($app) {
            if ($msg === 'kim') {
                $ws->send('siz #' . count($app->clients('/chat')) . ' ta mijozdan birisiz');
                return;
            }
            $app->broadcast('/chat', "[{$ws->data['ism']}] $msg", $ws);
            $ws->send("ok: $msg");
        },
        onOpen: function (WebSocket $ws) {
            $ws->data['ism'] = 'mijoz' . $ws->id;
        },
        onClose: function (WebSocket $ws, int $code) {
            fwrite(STDERR, "yopildi $code\n");
        },
    );
    $app->listen('127.0.0.1', $port, maxRequests: 6);
    exit(0);
}

$c = connect($port);
[$st, $h, $b] = http($c, 'GET', '/salom/Ali?x=1');
echo "$st | {$h['connection']} | $b\n";
[$st, $h, $b] = http($c, 'GET', '/salom/Vali'); // o'sha ulanish (keep-alive)
echo "$st | {$h['connection']} | $b\n";
[$st, $h, $b] = http($c, 'POST', '/qosh', json_encode(['sonlar' => [1, 2, 3.5]]), ['Content-Type' => 'application/json']);
echo "$st | $b\n";
[$st, $h, $b] = http($c, 'HEAD', '/salom/Ali');
echo "$st | len={$h['content-length']} | tana='" . $b . "'\n";
[$st, $h, $b] = http($c, 'GET', '/yoq');
echo "$st | $b\n";

$a = wsOpen($port, '/chat');
$bb = wsOpen($port, '/chat');
wsSend($a, 'kim');
[$op, $msg] = wsRecv($a);
echo "A <- $op $msg\n";
wsSend($a, 'salom hammaga');
[$op, $msg] = wsRecv($bb);
echo "B <- $op $msg\n";
[$op, $msg] = wsRecv($a);
echo "A <- $op $msg\n";
wsSend($bb, str_repeat('uzun ', 60)); // 300 bayt — 16 bitli uzunlik
[$op, $msg] = wsRecv($bb);
echo 'B <- ', $op, ' ', strlen($msg), "\n";
wsRecv($a);
wsSend($a, 'ping!', 0x9);
[$op, $msg] = wsRecv($a);
echo "A <- pong=$op $msg\n";
wsSend($a, chr(0x03) . chr(0xE8), 0x8); // yopish 1000
[$op, $msg] = wsRecv($a);
echo 'A <- close=', $op, ' kod=', (ord($msg[0]) << 8) | ord($msg[1]), "\n";
fclose($bb);
[$st, $h, $b] = http($c, 'GET', '/salom/oxirgi', '', ['Connection' => 'close']);
echo "$st | {$h['connection']} | $b\n";
pcntl_waitpid($pid, $status);
echo 'server chiqdi: ', pcntl_wexitstatus($status), "\n";

// ---------- 2) ko'p jarayonli rejim ----------
$port++;
$pid = pcntl_fork();
if ($pid === 0) {
    $app = new Server();
    $app->log = false;
    $app->get('/pid', fn () => Phpn\Http\Response::text((string)getmypid()));
    $app->listen('127.0.0.1', $port, workers: 4);
    exit(3); // nazoratchi SIGTERM'dan keyin shu yerga keladi
}
$pids = [];
$ok = 0;
for ($i = 0; $i < 40; $i++) {
    $c = connect($port);
    [$st, , $b] = http($c, 'GET', '/pid', '', ['Connection' => 'close']);
    $ok += $st === 'HTTP/1.1 200 OK';
    $pids[$b] = true;
    fclose($c);
}
echo "200 javoblar: $ok/40, server pid emas: ", var_export(!isset($pids[(string)$pid]), true), "\n";
posix_kill($pid, SIGTERM);
pcntl_waitpid($pid, $status);
echo 'nazoratchi chiqdi: ', pcntl_wexitstatus($status), "\n";
