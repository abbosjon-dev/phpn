<?php
// phpn-test: server server.php — ws() against a real WebSocket server (real PHP, started by tests/run.php); runs on
// every target: sockets on native, the browser WebSocket on web. JSON messages, the outbox, broadcast, reconnecting.
$url = 'ws://127.0.0.1:' . getenv('PHPN_TEST_PORT') . '/live';
$log = [];
$opened = 0;

/**
 * polls until $done() holds; $max is only a deadline for a failing run (a loaded machine can take seconds for the first
 * connection: the program's code is compiled on first use). $done reads $log by reference: an arrow function would
 * capture a copy of it and wait out the whole deadline every time.
 */
function waitFor(array $socks, callable $done, float $max = 30.0): void
{
    $t = microtime(true);
    while (!$done() && microtime(true) - $t < $max) {
        $socks[0]->wait(0.02);
        foreach (array_slice($socks, 1) as $s) {
            $s->poll();
        }
    }
}

$a = ws($url);
$a->retry = 0.2;
$a->onOpen(function () use (&$opened) { $opened++; });
$a->on(function ($m) use (&$log) { $log[] = 'A: ' . json_encode($m, JSON_UNESCAPED_UNICODE); });
$a->send(['text' => 'queued message ✓']);   // sent once connected
waitFor([$a], function () use (&$log) { return count($log) >= 2; });
echo 'connected: ', json_encode($a->connected), ' opened=', $opened, "\n";

$b = ws($url, json: false);
$b->on(function ($m) use (&$log) { $log[] = 'B: ' . $m; });
waitFor([$a, $b], function () use (&$log) { return count($log) >= 3; });
$b->send(['text' => 'hello everyone']);
waitFor([$a, $b], function () use (&$log) { return count($log) >= 5; });
$tail = array_splice($log, 3);
sort($tail);
foreach (array_merge($log, $tail) as $l) echo $l, "\n";

// the server restarts: the connection drops and comes back by itself
$log = [];
$a->send(['text' => 'restart']);
waitFor([$a], fn () => !$a->connected);
echo 'dropped: ', json_encode(!$a->connected), ' error=', json_encode($a->error !== ''), "\n";
waitFor([$a], function () use ($a, &$log) { return $a->connected && count($log) >= 1; });
echo 'reconnected: ', json_encode($a->connected), ' opened=', $opened, ' ', $log[0] ?? '', "\n";
$a->close();
$b->close();
echo 'closed: ', json_encode($a->connected), "\n";
