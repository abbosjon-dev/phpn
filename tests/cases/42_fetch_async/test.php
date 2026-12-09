<?php
// phpn-test: serial (it times concurrent requests)
// phpn-test: server server.php — http()->async(): concurrent requests (two slow ones finish together), callback
// order, errors, cancel(), wait(), Pending::all(), the offline queue. Runs on every target: curl_multi on native,
// worker threads on Windows/Android, the browser fetch() API (without blocking) on web.
use Phpn\Net\FetchError;
use Phpn\Net\Pending;

$base = getenv('PHPN_TEST_SERVER');
$api = http($base);

// two slow requests at once: ~500 ms in total, not 800 ms; the faster one answers first
$t0 = microtime(true);
$log = [];
$a = $api->async()->get('/slow', ['ms' => 500, 'id' => 'a'])->then(function ($r) use (&$log) {
    $log[] = "a:{$r['id']}";
});
$b = $api->async()->get('/slow', ['ms' => 300, 'id' => 'b'])->then(function ($r) use (&$log) {
    $log[] = "b:{$r['id']}";
});
echo 'started: a=', json_encode($a->done()), ' b=', json_encode($b->done()), ' in flight=', Pending::inFlight(), "\n";
$all = Pending::all(['a' => $a, 'b' => $b])->wait();
$ms = (microtime(true) - $t0) * 1000;
echo 'order: ', implode(' ', $log), "\n";
echo 'all: ', json_encode($all), "\n";
echo 'concurrent: ', json_encode($ms >= 450 && $ms < 780), $ms >= 780 ? " ($ms ms)" : '', "\n";

// callbacks: then (in order) -> finally; errors go to catch
$steps = [];
$api->async()->get('/slow', ['ms' => 50, 'id' => 'c'])
    ->then(function ($r) use (&$steps) { $steps[] = 'then1'; })
    ->then(function ($r) use (&$steps) { $steps[] = 'then2'; })
    ->catch(function (FetchError $e) use (&$steps) { $steps[] = 'catch'; })
    ->finally(function () use (&$steps) { $steps[] = 'finally'; });
$api->async()->get('/fail')
    ->then(function ($r) use (&$steps) { $steps[] = 'fail-then'; })
    ->catch(function (FetchError $e) use (&$steps) { $steps[] = "fail-catch:{$e->status}:{$e->getMessage()}"; })
    ->finally(function () use (&$steps) { $steps[] = 'fail-finally'; });
$down = http('http://127.0.0.1:1');
$down->async()->get('/nothing')
    ->catch(function (FetchError $e) use (&$steps) { $steps[] = 'offline:' . json_encode($e->offline()); });
echo 'loop: ', json_encode(PhpnLoop::wait(5)), "\n";
sort($steps);
echo 'steps: ', implode(' ', $steps), "\n";

// cancel: then/catch never run, finally does
$out = [];
$c = $api->async()->get('/slow', ['ms' => 300, 'id' => 'x'])
    ->then(function ($r) use (&$out) { $out[] = 'then'; })
    ->finally(function () use (&$out) { $out[] = 'finally'; });
$c->cancel();
PhpnLoop::wait(1);
echo 'cancel: ', implode(' ', $out), ' done=', json_encode($c->done()), ' cancelled=', json_encode($c->cancelled),
    ' in flight=', Pending::inFlight(), "\n";

// wait() returns the value or throws; writes; request() gives a raw Reply
echo 'post: ', json_encode($api->async()->post('/echo', ['text' => 'Hi ✓'])->wait(), JSON_UNESCAPED_UNICODE), "\n";
try {
    $api->async()->get('/fail')->wait();
} catch (FetchError $e) {
    echo 'wait threw: ', $e->status, ' ', $e->getMessage(), "\n";
}
$reply = $api->async()->request('GET', '/missing')->wait();
echo 'request: ', $reply->status, ' ', $reply->data()['error'], "\n";
// a callback registered after settling runs at once
$p = $api->async()->get('/slow', ['ms' => 10, 'id' => 'late']);
$p->wait();
$p->then(function ($r) { echo 'late then: ', $r['id'], "\n"; });

// the offline queue: a write that cannot be sent is queued and the Pending resolves with null
$cache = sys_get_temp_dir() . '/phpn-fetch-async-' . getmypid();
$down->cacheDir = $cache;
$q = $down->async()->post('/api/tasks', ['text' => 'later'], queue: true);
echo 'queued: ', json_encode($q->wait()), ' queued=', json_encode($q->queued), ' pending=', $down->pending(), "\n";
foreach (glob("$cache/*") ?: [] as $f) unlink($f);
@rmdir($cache);
