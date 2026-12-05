<?php
// phpn-test: server router.php — http() against a real server (php -S, started by tests/run.php); runs on every
// target: sockets on native, the browser fetch() API on web. JSON, 201/204/404/422, binary bodies, headers,
// offline queue (the server is stopped and started again) and the offline cache.
use Phpn\Net\FetchError;

$base = getenv('PHPN_TEST_SERVER');
$cache = sys_get_temp_dir() . '/phpn-fetch-server-' . getmypid();
$api = http($base);
$api->cacheDir = $cache;

$r = $api->get('/api/tasks', ['q' => 'bread'], cache: true);
echo 'GET: ', json_encode($r), ' offline=', json_encode($api->offline), "\n";

$t = $api->withToken('secret')->post('/api/tasks', ['text' => 'Read a book ✓']);
echo 'POST: ', json_encode($t, JSON_UNESCAPED_UNICODE), "\n";

try {
    $api->post('/api/tasks', ['text' => 'ab']);
} catch (FetchError $e) {
    echo '422: ', $e->status, ' ', $e->getMessage(), ' ', json_encode($e->fields()), ' offline=', json_encode($e->offline()), "\n";
}
echo 'DELETE: ', json_encode($api->delete('/api/tasks/1')), "\n";
try {
    $api->get('/api/missing');
} catch (FetchError $e) {
    echo '404: ', $e->status, ' ', $e->getMessage(), "\n";
}
echo 'text: ', $api->get('/hello'), "\n";
$x = $api->request('GET', '/bytes');
echo 'bytes: ', $x->status, ' len=', strlen($x->body), ' md5=', md5($x->body) === md5(implode('', array_map('chr', range(0, 255)))) ? 'ok' : 'bad',
    ' x-count=', $x->header('X-Count'), ' type=', $x->header('content-type'), "\n";

// offline: the server is stopped through the control port of tests/serve.php — its reply comes once the server's port
// refuses connections, and the server stays down until GET /up below (no timers: a slow client sees the same thing)
$control = http(getenv('PHPN_TEST_CONTROL'));
$control->get('/down');
$down = false;
try {
    $api->request('GET', '/hello');
} catch (FetchError $e) {
    $down = $e->offline();
}
echo 'down: ', json_encode($down), "\n";
$r = $api->get('/api/tasks', ['q' => 'bread'], cache: true);
echo 'offline GET: ', count($r['tasks']), ' items, offline=', json_encode($api->offline), "\n";
try {
    $api->get('/api/tasks');
} catch (FetchError $e) {
    echo 'uncached: status=', $e->status, ' offline=', json_encode($e->offline()), "\n";
}
echo 'queue: ', json_encode($api->post('/api/tasks', ['text' => 'Offline 1'], queue: true)), ' queued=', json_encode($api->queued);
$api->post('/api/tasks', ['text' => 'x'], queue: true);
$api->post('/api/tasks', ['text' => 'Offline 2'], queue: true);
echo ' pending=', $api->pending(), ' flush=', $api->flush(), "\n";

// back online (the reply comes once the server accepts connections): the queue is sent in order, the rejected
// request goes to $api->failed
$control->get('/up');
$n = $api->flush();
echo 'flush: ', $n, ' pending=', $api->pending(), ' rejected=', count($api->failed), ' (', $api->failed[0][3] ?? '', ")\n";
echo 'after: ', json_encode($api->get('/api/tasks')['tasks'], JSON_UNESCAPED_UNICODE), "\n";

foreach (glob("$cache/*") ?: [] as $f) unlink($f);
@rmdir($cache);
