<?php
// phpn-test: native-only (fork) — http() client: JSON against a real server, 201/204/404/422, offline cache
use Phpn\Http\Server;
use Phpn\Http\Request;
use Phpn\Net\FetchError;

$port = 19000 + getmypid() % 3000;
$cache = sys_get_temp_dir() . '/phpn-fetch-test-' . getmypid();

// no server yet: writes go to the queue
$api = http("http://127.0.0.1:$port");
$api->cacheDir = $cache;
echo 'queue: ', json_encode($api->post('/api/tasks', ['text' => 'Offline 1'], queue: true)), ' queued=', json_encode($api->queued);
$api->post('/api/tasks', ['text' => 'x'], queue: true);
$api->post('/api/tasks', ['text' => 'Offline 2'], queue: true);
echo ' pending=', $api->pending(), ' flush=', $api->flush(), "\n";

$pid = pcntl_fork();
if ($pid === 0) {
    $tasks = [['id' => 1, 'text' => 'Buy bread', 'done' => false]];
    $s = new Server();
    $s->log = false;
    $s->get('/api/tasks', function (Request $r) use (&$tasks) { return ['tasks' => array_column($tasks, 'text'), 'q' => $r->query('q')]; });
    $s->post('/api/tasks', function (Request $r) use (&$tasks) {
        $d = $r->validate(text: 'required|min:3');
        $t = ['id' => count($tasks) + 1, 'text' => $d['text'], 'done' => false];
        $tasks[] = $t;
        return new \Phpn\Http\Response(json_encode($t), 201, ['Content-Type' => 'application/json']);
    });
    $s->delete('/api/tasks/{id}', fn (Request $r) => true);
    $s->get('/hello', fn () => 'plain text');
    $s->listen('127.0.0.1', $port, 10);
    exit(0);
}

usleep(300000);
echo 'flush: ', $api->flush(), ' pending=', $api->pending(), ' rejected=', count($api->failed), ' (', $api->failed[0][3], ")\n";

$r = $api->get('/api/tasks', ['q' => 'bread'], cache: true);
echo 'GET: ', json_encode($r), ' offline=', json_encode($api->offline), "\n";

$t = $api->post('/api/tasks', ['text' => 'Read a book ✓']);
echo 'POST: ', json_encode($t, JSON_UNESCAPED_UNICODE), "\n";

try {
    $api->post('/api/tasks', ['text' => 'ab']);
} catch (FetchError $e) {
    echo '422: ', $e->status, ' ', $e->getMessage(), ' ', json_encode($e->fields()), "\n";
}

echo 'DELETE: ', json_encode($api->delete('/api/tasks/1')), "\n";

try {
    $api->get('/api/missing');
} catch (FetchError $e) {
    echo '404: ', $e->status, ' ', $e->getMessage(), "\n";
}

echo 'text: ', $api->get('/hello'), "\n";
$x = $api->request('GET', '/api/missing');
echo 'request: ', $x->status, ' ok=', json_encode($x->ok()), "\n";

pcntl_waitpid($pid, $st);

// the server stopped — the cache works
$r = $api->get('/api/tasks', ['q' => 'bread'], cache: true);
echo 'offline GET: ', count($r['tasks']), ' items, offline=', json_encode($api->offline), "\n";
try {
    $api->get('/api/tasks');
} catch (FetchError $e) {
    echo 'uncached: offline=', json_encode($e->offline()), "\n";
}
foreach (glob("$cache/*") as $f) unlink($f);
rmdir($cache);
