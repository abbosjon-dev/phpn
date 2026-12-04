<?php
// phpn-test: native-only (fork) — ws() mijoz: ulanish, JSON xabarlar, broadcast, qayta ulanish
use Phpn\Http\Server;
use Phpn\Http\WebSocket;

$port = 23000 + getmypid() % 3000;

function server(int $port, int $max) {
    $s = new Server();
    $s->log = false;
    $s->ws('/jonli',
        fn (WebSocket $w, string $m) => $s->broadcast('/jonli', json_encode(['kimdan' => $w->id, 'matn' => json_decode($m, true)['matn']])),
        fn (WebSocket $w) => $w->send(json_encode(['tur' => 'salom', 'id' => $w->id])));
    $s->listen('127.0.0.1', $port, $max);
}

// server hali yo'q: mijoz kutadi va qayta ulanadi
$a = ws("ws://127.0.0.1:$port/jonli");
$a->retry = 0.2;
$log = [];
$a->on(function ($m) use (&$log) { $log[] = 'A: ' . json_encode($m, JSON_UNESCAPED_UNICODE); });
$a->send(['matn' => 'navbatdagi xabar']);
$a->wait(0.3);
echo 'ulanmagan: ', json_encode($a->connected), ' xato=', json_encode(str_starts_with($a->error, "ulanib bo'lmadi")), "\n";

$pid = pcntl_fork();
if ($pid === 0) {
    server($port, 1000);
    exit(0);
}
$t = microtime(true);
while (count($log) < 2 && microtime(true) - $t < 3) PhpnLoop::run();
$b = ws("ws://127.0.0.1:$port/jonli");
$b->on(function ($m) use (&$log) { $log[] = 'B: ' . json_encode($m, JSON_UNESCAPED_UNICODE); });
$t = microtime(true);
while (count($log) < 3 && microtime(true) - $t < 3) PhpnLoop::run();
$b->send(['matn' => 'salom hammaga']);
$t = microtime(true);
while (count($log) < 5 && microtime(true) - $t < 3) PhpnLoop::run();
$tail = array_splice($log, 3);
sort($tail);
foreach (array_merge($log, $tail) as $l) echo $l, "\n";
posix_kill($pid, 15);
pcntl_waitpid($pid, $st);
$a->wait(0.3);
echo 'server to\'xtadi: ', json_encode($a->connected), "\n";
