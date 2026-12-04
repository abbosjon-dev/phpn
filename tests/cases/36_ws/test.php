<?php
// phpn-test: native-only (fork) — ws() client: connecting, JSON messages, broadcast, reconnecting
use Phpn\Http\Server;
use Phpn\Http\WebSocket;

$port = 23000 + getmypid() % 3000;

function server(int $port, int $max) {
    $s = new Server();
    $s->log = false;
    $s->ws('/live',
        fn (WebSocket $w, string $m) => $s->broadcast('/live', json_encode(['from' => $w->id, 'text' => json_decode($m, true)['text']])),
        fn (WebSocket $w) => $w->send(json_encode(['type' => 'hello', 'id' => $w->id])));
    $s->listen('127.0.0.1', $port, $max);
}

// no server yet: the client waits and reconnects
$a = ws("ws://127.0.0.1:$port/live");
$a->retry = 0.2;
$log = [];
$a->on(function ($m) use (&$log) { $log[] = 'A: ' . json_encode($m, JSON_UNESCAPED_UNICODE); });
$a->send(['text' => 'queued message']);
$a->wait(0.3);
echo 'not connected: ', json_encode($a->connected), ' error=', json_encode(str_starts_with($a->error, 'cannot connect')), "\n";

$pid = pcntl_fork();
if ($pid === 0) {
    server($port, 1000);
    exit(0);
}
$t = microtime(true);
while (count($log) < 2 && microtime(true) - $t < 3) PhpnLoop::run();
$b = ws("ws://127.0.0.1:$port/live");
$b->on(function ($m) use (&$log) { $log[] = 'B: ' . json_encode($m, JSON_UNESCAPED_UNICODE); });
$t = microtime(true);
while (count($log) < 3 && microtime(true) - $t < 3) PhpnLoop::run();
$b->send(['text' => 'hello everyone']);
$t = microtime(true);
while (count($log) < 5 && microtime(true) - $t < 3) PhpnLoop::run();
$tail = array_splice($log, 3);
sort($tail);
foreach (array_merge($log, $tail) as $l) echo $l, "\n";
posix_kill($pid, 15);
pcntl_waitpid($pid, $st);
$a->wait(0.3);
echo 'server stopped: ', json_encode($a->connected), "\n";
