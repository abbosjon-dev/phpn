<?php
// phpn-test: native-only (fork) — http() klient: haqiqiy server bilan JSON, 201/204/404/422, offline kesh
use Phpn\Http\Server;
use Phpn\Http\Request;
use Phpn\Net\FetchError;

$port = 19000 + getmypid() % 3000;
$kesh = sys_get_temp_dir() . '/phpn-fetch-test-' . getmypid();

// server hali yo'q: yozishlar navbatga tushadi
$api = http("http://127.0.0.1:$port");
$api->cacheDir = $kesh;
echo 'navbat: ', json_encode($api->post('/api/vazifalar', ['matn' => 'Oflayn 1'], queue: true)), ' queued=', json_encode($api->queued);
$api->post('/api/vazifalar', ['matn' => 'x'], queue: true);
$api->post('/api/vazifalar', ['matn' => 'Oflayn 2'], queue: true);
echo ' pending=', $api->pending(), ' flush=', $api->flush(), "\n";

$pid = pcntl_fork();
if ($pid === 0) {
    $vazifalar = [['id' => 1, 'matn' => 'Non olish', 'tayyor' => false]];
    $s = new Server();
    $s->log = false;
    $s->get('/api/vazifalar', function (Request $r) use (&$vazifalar) { return ['vazifalar' => array_column($vazifalar, 'matn'), 'q' => $r->query('q')]; });
    $s->post('/api/vazifalar', function (Request $r) use (&$vazifalar) {
        $d = $r->validate(matn: 'required|min:3');
        $v = ['id' => count($vazifalar) + 1, 'matn' => $d['matn'], 'tayyor' => false];
        $vazifalar[] = $v;
        return new \Phpn\Http\Response(json_encode($v), 201, ['Content-Type' => 'application/json']);
    });
    $s->delete('/api/vazifalar/{id}', fn (Request $r) => true);
    $s->get('/salom', fn () => 'oddiy matn');
    $s->listen('127.0.0.1', $port, 10);
    exit(0);
}

usleep(300000);
echo 'flush: ', $api->flush(), ' pending=', $api->pending(), ' rad etildi=', count($api->failed), ' (', $api->failed[0][3], ")\n";

$r = $api->get('/api/vazifalar', ['q' => 'non'], cache: true);
echo 'GET: ', json_encode($r), ' offline=', json_encode($api->offline), "\n";

$v = $api->post('/api/vazifalar', ['matn' => 'Kitob o‘qish']);
echo 'POST: ', json_encode($v, JSON_UNESCAPED_UNICODE), "\n";

try {
    $api->post('/api/vazifalar', ['matn' => 'ab']);
} catch (FetchError $e) {
    echo '422: ', $e->status, ' ', $e->getMessage(), ' ', json_encode($e->fields()), "\n";
}

echo 'DELETE: ', json_encode($api->delete('/api/vazifalar/1')), "\n";

try {
    $api->get('/api/yoq');
} catch (FetchError $e) {
    echo '404: ', $e->status, ' ', $e->getMessage(), "\n";
}

echo 'matn: ', $api->get('/salom'), "\n";
$x = $api->request('GET', '/api/yoq');
echo 'request: ', $x->status, ' ok=', json_encode($x->ok()), "\n";

pcntl_waitpid($pid, $st);

// server to'xtadi — kesh ishlaydi
$r = $api->get('/api/vazifalar', ['q' => 'non'], cache: true);
echo 'offline GET: ', count($r['vazifalar']), ' ta, offline=', json_encode($api->offline), "\n";
try {
    $api->get('/api/vazifalar');
} catch (FetchError $e) {
    echo 'keshsiz: offline=', json_encode($e->offline()), "\n";
}
foreach (glob("$kesh/*") as $f) unlink($f);
rmdir($kesh);
