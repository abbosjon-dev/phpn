<?php
// phpn-test: no-web (no RSA/EC signing backend and no server in WebAssembly); Android/Windows need mbedTLS (tools/build-mbedtls.sh)
// Phpn\Queue, Phpn\Schedule, Phpn\Cron, Phpn\Push, Phpn\Jwt in one process with a fake clock: cron parsing and
// next-run times, the sync driver, Queue::fake(), the database driver (delays, priorities, retries with backoff,
// failed jobs, retry, two workers on one database, stale reservations), the scheduler's due logic and overlap lock,
// Push::fake(), FCM and APNs requests through a fake transport (RS256 / ES256 JWTs), the device registry and routes.
// keys/ holds throwaway keys made for this test only.

use App\Jobs\AlwaysFails;
use App\Jobs\Cleanup;
use App\Jobs\Flaky;
use App\Jobs\SendReport;
use Phpn\Clock;
use Phpn\Cron;
use Phpn\Http\Request;
use Phpn\Job;
use Phpn\Jwt;
use Phpn\Mutex;
use Phpn\Push;
use Phpn\Queue;
use Phpn\Queue\DatabaseQueue;
use Phpn\Schedule;
use Phpn\Server;
use Phpn\Web\Db;

date_default_timezone_set('UTC');

/** a job declared in the entry file (registered like the ones under app/) */
final class Greet extends Job
{
    public function __construct(public string $who, public int $times = 1)
    {
    }

    public function handle(): string
    {
        echo '  ' . rtrim(str_repeat("hello {$this->who}! ", $this->times)) . "\n";
        return 'greeted';
    }
}

function section(string $title): void
{
    echo "\n== $title ==\n";
}

function at(string $s): int
{
    [$d, $t] = explode(' ', $s . ' ');
    [$y, $m, $dd] = array_map('intval', explode('-', $d));
    $hms = array_map('intval', explode(':', $t . ':0:0'));
    return mktime($hms[0], $hms[1], $hms[2], $m, $dd, $y);
}

function when(int $ts): string
{
    return date('D Y-m-d H:i', $ts);
}

// ---------------------------------------------------------------- cron
section('cron');
$exprs = ['* * * * *', '*/15 * * * *', '0 3 * * *', '30 9 * * 1-5', '0 0 1 * *', '0 12 * * sun', '5,35 */6 * * *',
    '0 0 13 * fri', '@hourly', '@weekly', '0 22 * * 7', '10-20/5 8 * jan,jul *', '0 0 29 2 *'];
$at = at('2026-03-06 08:14:30'); // a Friday
echo 'from ', when($at), "\n";
foreach ($exprs as $e) {
    $n1 = Cron::next($e, $at);
    $n2 = Cron::next($e, $n1);
    echo str_pad($e, 24), ' due now: ', Cron::isDue($e, $at) ? 'yes' : 'no ', '  next: ', when($n1), ', ', when($n2), "\n";
}
foreach (['0 3 * *', '61 * * * *', '* 24 * * *', '*/0 * * * *', 'x * * * *', '5-1 * * * *', '* * 0 * *', '* * * 13 *'] as $bad) {
    try {
        Cron::parse($bad);
        echo "accepted: $bad\n";
    } catch (\InvalidArgumentException $e) {
        echo 'rejected: ', $e->getMessage(), "\n";
    }
}
echo 'valid(@daily): ', var_export(Cron::valid('@daily'), true), ', valid(@often): ', var_export(Cron::valid('@often'), true), "\n";
// day of month and day of week both restricted: either matches (Vixie cron)
$fri13 = 0;
for ($d = at('2026-01-01 00:00'); $d < at('2027-01-01 00:00'); $d += 86400) {
    $fri13 += Cron::isDue('0 0 13 * 5', $d) ? 1 : 0;
}
echo "days matching '0 0 13 * 5' in 2026: $fri13\n";

// ---------------------------------------------------------------- sync driver
section('sync driver');
Clock::fake(at('2026-03-06 09:00:00'));
echo 'default connection: ', Queue::defaultConnection(), "\n";
var_dump(dispatch(new SendReport(7)));
dispatch((new SendReport(8, 'csv'))->delay(600)); // sync ignores delays
echo 'dispatch_sync: ', dispatch_sync(new Greet('sync', 2)), "\n";
try {
    dispatch(new AlwaysFails('sync failure', ['a', 'b']));
} catch (\LogicException $e) {
    echo 'rethrown: ', $e->getMessage(), "\n";
}

section('Queue::fake');
Queue::fake();
dispatch(new SendReport(1));
dispatch(new Greet('fake'));
Queue::push(new SendReport(2, 'html'), 'reports', 30);
echo count(Queue::pushed()), ' pushed, ', count(Queue::pushed(SendReport::class)), " SendReport\n";
foreach (Queue::pushed(SendReport::class) as $j) {
    echo "  user {$j->userId} {$j->format} queue=" . ($j->queue ?? 'default') . " delay={$j->delaySeconds}\n";
}
Queue::$fakes = null;

section('payloads');
echo Queue::serialize(new SendReport(5, 'xls', 'monthly')), "\n";
echo Queue::serialize(new AlwaysFails('x', ['t1'])), "\n";
echo Queue::serialize(new Cleanup()), "\n";
$back = Queue::unserialize('{"job":"App\\\\Jobs\\\\SendReport","args":{"userId":"9"}}');
echo get_class($back), ' ', var_export($back->userId, true), ' ', $back->format, ' ', var_export($back->note, true), "\n";
foreach (['{"job":"Nope","args":{}}', 'not json'] as $p) {
    try {
        Queue::unserialize($p);
    } catch (\RuntimeException $e) {
        echo 'error: ', $e->getMessage(), "\n";
    }
}
$names = array_map(fn ($k) => str_replace('App\\Jobs\\', '', $k), array_keys(Queue::$jobs));
sort($names);
echo 'registered: ', implode(', ', $names), "\n";

// ---------------------------------------------------------------- database driver
section('database driver');
Queue::$testing = false; // (under `phpn test` Queue::use() is ignored and everything runs synchronously)
$db = new Db('sqlite::memory:');
Queue::use('database', db: $db);
echo 'default connection: ', Queue::defaultConnection(), "\n";
Clock::fake(at('2026-03-06 10:00:00'));
$a = dispatch(new SendReport(1));
$b = dispatch((new SendReport(2, 'csv'))->delay(90));
$c = dispatch((new Greet('mail queue'))->onQueue('mail'));
$d = Queue::later(30, new SendReport(3, 'html', 'later'));
echo "ids: $a $b $c $d; tables: ", implode(', ', array_column($db->sql("SELECT name FROM sqlite_master WHERE type = 'table' AND name LIKE '%jobs' ORDER BY name"), 'name')), "\n";
echo 'sizes: default=', Queue::size(), ' mail=', Queue::size('mail'), "\n";
echo "-- worker (stop when empty)\n";
$n = Queue::work('default', stopWhenEmpty: true);
echo "ran $n\n";
Clock::travel(30);
echo "-- +30s, --once on mail,default\n";
for ($i = 0; $i < 3; $i++) {
    $n = Queue::work('mail,default', once: true);
    echo "ran $n\n";
}
dispatch((new SendReport(4))->delay(50));
dispatch((new SendReport(5))->delay(100));
dispatch((new SendReport(6))->delay(500));
echo "-- worker loop with sleep (the fake clock moves), at most 2 jobs\n";
$n = Queue::work('default', sleep: 20, maxJobs: 2);
echo "ran $n\n";
echo 'now ', date('H:i:s', Clock::now()), ', sizes: default=', Queue::size(), "\n";

section('retries, backoff, failed jobs');
Clock::fake(at('2026-03-06 11:00:00'));
dispatch(new Flaky('twice', 2));      // tries 3, backoff [10, 30]: fails, +10s, fails, +30s, works
dispatch(new Flaky('forever', 5));    // fails 3 times -> failed_jobs
dispatch(new AlwaysFails('bad input', ['x'])); // tries 2 (BaseJob), backoff 5
for ($round = 0; $round < 6; $round++) {
    $n = Queue::work('default', stopWhenEmpty: true);
    echo "round $round at +" . (Clock::now() - at('2026-03-06 11:00:00')) . "s: ran $n, waiting " . Queue::size() . "\n";
    Clock::travel(10);
}
foreach (Queue::failed() as $f) {
    echo "failed #{$f['id']} {$f['job']} on {$f['queue']} at " . date('H:i:s', $f['failed_at']) . ": {$f['exception']}\n";
}
echo "-- queue:failed\n";
Queue::cli(['phpn', 'queue:failed']);
echo "-- retry 2\n";
Flaky::$runs['forever'] = 5; // the next run works
Queue::cli(['phpn', 'queue:retry', '2']);
Queue::work('default', stopWhenEmpty: true);
echo 'failed left: ', count(Queue::failed()), "\n";
Queue::cli(['phpn', 'queue:retry', '99']);
echo "-- retry all (fails again), then forget all\n";
echo 'retried ', Queue::retry('all'), "\n";
Queue::work('default', stopWhenEmpty: true);
Clock::travel(5);
Queue::work('default', stopWhenEmpty: true);
echo 'forgot ', Queue::forget('all'), ', failed left: ', count(Queue::failed()), "\n";
echo "-- a payload this program cannot load\n";
$db->sql('INSERT INTO "jobs" ("queue", "payload", "attempts", "available_at", "created_at") VALUES (?, ?, 0, ?, ?)',
    ['default', '{"job":"App\\\\Jobs\\\\Gone","args":{}}', Clock::now(), Clock::now()]);
Queue::work('default', stopWhenEmpty: true);
echo count(Queue::failed()), " failed\n";
Queue::forget('all');

section('two workers, one database');
$file = sys_get_temp_dir() . '/phpn-test-queue-' . getmypid() . '.db';
@unlink($file);
$w1 = new DatabaseQueue(new Db("sqlite:$file"), retryAfter: 60);
$w2 = new DatabaseQueue(new Db("sqlite:$file"), retryAfter: 60);
for ($i = 1; $i <= 5; $i++) {
    $w1->push(Queue::serialize(new SendReport($i)), 'default', Clock::now());
}
$got = [];
for ($i = 0; $i < 3; $i++) {
    foreach ([$w1, $w2] as $k => $w) {
        $r = $w->pop('default', Clock::now());
        if ($r !== null) {
            $got[] = 'w' . ($k + 1) . ':#' . $r->id;
        }
    }
}
echo 'reserved: ', implode(' ', $got), "\n";
echo 'nothing left for w2: ', var_export($w2->pop('default', Clock::now()), true), "\n";
Clock::travel(61); // the reservations are stale (a worker died): handed out again, attempts counted
$r = $w2->pop('default', Clock::now());
echo "after 61s w2 gets #{$r->id} (attempt {$r->attempts})\n";
Queue::process($w2, $r);
echo 'jobs left: ', $w1->size('default'), "\n";
@unlink($file);

// ---------------------------------------------------------------- scheduler
section('scheduler');
Queue::use('sync');
Mutex::$dir = sys_get_temp_dir() . '/phpn-test-locks-' . getmypid();
@mkdir(Mutex::$dir);
Schedule::$log = fn (string $line) => print("$line\n");
$runs = [];
Schedule::job(new Cleanup())->daily()->at('03:00');
Schedule::call(function () use (&$runs) { $runs[] = 'heartbeat'; })->everyMinute()->name('heartbeat')
    ->when(fn () => (int)date('i', Clock::now()) % 2 === 0)->skip(fn () => date('H:i', Clock::now()) === '02:58');
Schedule::call(function () use (&$runs) { $runs[] = 'five'; }, 'every-5')->cron('*/5 * * * *')->withoutOverlapping();
Schedule::call(fn () => throw new \RuntimeException('boom'), 'broken')->hourly();
Schedule::job(new SendReport(42, 'weekly'))->weeklyOn(1, '8:30')->name('weekly report');
Schedule::call(fn () => null, 'weekdays')->weekdays()->dailyAt('9:15');
Schedule::call(fn () => null, 'twice')->twiceDaily(1, 13, 5);
Schedule::call(fn () => null, 'monthly')->monthlyOn(15, '6:00');
Clock::fake(at('2026-03-07 02:55:20')); // Saturday
echo "-- schedule:list\n";
Queue::cli(['phpn', 'schedule:list']);
echo "-- ticking minute by minute from 02:55 to 03:06 (twice per minute: the second tick does nothing)\n";
for ($i = 0; $i < 12; $i++) {
    $n = Schedule::tick() + Schedule::tick();
    Clock::travel(60);
}
echo 'closure runs: ', implode(' ', $runs), "\n";
echo "-- withoutOverlapping: the lock is held (a run still going in another process)\n";
$five = Schedule::$tasks[2];
Clock::fake(at('2026-03-07 04:00:00'));
Mutex::acquire($five->mutexKey(), 600);
Schedule::run();
Mutex::release($five->mutexKey());
Schedule::run();
echo 'locked after run: ', var_export(Mutex::locked($five->mutexKey()), true), "\n";
echo "-- a lock left by a crashed run expires\n";
Mutex::acquire($five->mutexKey(), 60);
Clock::travel(61);
var_dump(Mutex::acquire($five->mutexKey(), 60));
Mutex::release($five->mutexKey());
echo "-- due on Monday 2026-03-09 08:30: ", implode(', ', array_map(fn ($t) => $t->label(), Schedule::due(at('2026-03-09 08:30:00')))), "\n";
echo "-- schedule:work for 3 minutes from 13:04:30\n";
Clock::fake(at('2026-03-09 13:04:30'));
Schedule::work(3);
echo 'now ', date('H:i:s', Clock::now()), "\n";
echo "-- bad time\n";
try {
    Schedule::call(fn () => null)->at('25:00');
} catch (\InvalidArgumentException $e) {
    echo $e->getMessage(), "\n";
}
Schedule::clear();
echo 'tasks after clear: ', count(Schedule::$tasks), "\n";
@rmdir(Mutex::$dir);

// ---------------------------------------------------------------- JWT
section('jwt');
$hs = Jwt::encode(['sub' => 'u1', 'exp' => Clock::now() + 60], 'secret');
echo $hs, "\n";
echo json_encode(Jwt::decode($hs, 'secret', 'HS256', Clock::now())), "\n";
foreach ([[$hs . 'x', 'secret'], [$hs, 'other']] as [$tok, $key]) {
    try {
        Jwt::decode($tok, $key, 'HS256', Clock::now());
    } catch (\RuntimeException $e) {
        echo 'rejected: ', $e->getMessage(), "\n";
    }
}
try {
    Jwt::decode($hs, 'secret', 'HS256', Clock::now() + 61);
} catch (\RuntimeException $e) {
    echo 'rejected: ', $e->getMessage(), "\n";
}
$rsa = (string)file_get_contents(__DIR__ . '/keys/rsa.pem');
$ec = (string)file_get_contents(__DIR__ . '/keys/ec.pem');
$rs = Jwt::encode(['iss' => 'phpn', 'iat' => 1700000000], $rsa, 'RS256', ['kid' => 'k1']);
echo 'RS256: ', strlen($rs), ' chars, sha1 ', sha1($rs), ' (PKCS#1 v1.5 is deterministic)', "\n";
echo 'RS256 verifies with the public key: ', json_encode(Jwt::decode($rs, (string)file_get_contents(__DIR__ . '/keys/rsa.pub'), 'RS256', 1700000000)), "\n";
$es = Jwt::encode(['iss' => 'TEAM', 'iat' => 1700000000], $ec, 'ES256', ['kid' => 'KEY']);
$sig = Jwt::unb64(explode('.', $es)[2]);
echo 'ES256 signature: ', strlen($sig), ' bytes (r || s); verifies: ', json_encode(Jwt::decode($es, (string)file_get_contents(__DIR__ . '/keys/ec.pub'), 'ES256', 1700000000)), "\n";
echo 'DER round trip: ', var_export(Jwt::derToRaw(Jwt::rawToDer($sig), 32) === $sig, true), "\n";
echo 'wrong key: ', var_export(Jwt::verify('a.b', $sig, (string)file_get_contents(__DIR__ . '/keys/ec.pub'), 'ES256'), true), "\n";

// ---------------------------------------------------------------- push
section('Push::fake');
Push::$db = new Db('sqlite::memory:');
Push::fake();
Push::register('fcm-token-a', 'android', 1);
Push::register(str_repeat('ab', 32), 'ios', 1);
Push::register('fcm-token-b', 'android', 2);
Push::register('fcm-token-a', 'android', 3); // the device signed in as another user
echo json_encode(Push::devices()), "\n";
$res = Push::send('fcm-token-b', title: 'Hello', body: 'World', data: ['task' => 7, 'urgent' => true, 'tags' => ['a']]);
echo json_encode($res), "\n";
Push::toUser(1, title: 'For user 1', body: 'only the iPhone is left', options: ['badge' => 3]);
Push::send([str_repeat('cd', 32), 'unknown-token'], body: 'guessing platforms');
foreach (Push::sent() as $m) {
    echo "{$m['platform']} {$m['token']}: " . json_encode($m['payload']) . "\n";
}
echo count(Push::sent('fcm-token-b')), " sent to fcm-token-b\n";

section('FCM (fake transport)');
$requests = [];
Push::$driver = 'live';
Push::$transport = function (string $method, string $url, array $headers, string $body, bool $h2) use (&$requests): array {
    $requests[] = [$method, $url, $headers, $body, $h2];
    if (str_contains($url, 'oauth2')) {
        return [200, '{"access_token":"ya29.fake","expires_in":3599,"token_type":"Bearer"}'];
    }
    if (str_contains($url, 'fcm.googleapis.com')) {
        $msg = json_decode($body, true)['message'];
        return $msg['token'] === 'fcm-token-b'
            ? [404, '{"error":{"code":404,"status":"NOT_FOUND","details":[{"@type":"type.googleapis.com/google.firebase.fcm.v1.FcmError","errorCode":"UNREGISTERED"}]}}']
            : [200, '{"name":"projects/demo-app/messages/0:1700000000"}'];
    }
    if (str_contains($url, 'push.apple.com')) {
        return str_contains($url, 'cdcd') ? [410, '{"reason":"Unregistered"}'] : [200, ''];
    }
    return [500, ''];
};
Push::fcm(['type' => 'service_account', 'project_id' => 'demo-app', 'private_key_id' => 'kid-1', 'private_key' => $rsa,
    'client_email' => 'push@demo-app.iam.gserviceaccount.com', 'token_uri' => 'https://oauth2.googleapis.com/token']);
Clock::fake(1700000000);
echo json_encode(Push::send('fcm-token-a', title: 'Live', body: 'via FCM', data: ['id' => 1], options: ['channel' => 'reminders', 'priority' => 'high', 'ttl' => 600])), "\n";
echo json_encode(Push::send('fcm-token-b', body: 'stale token')), "\n";
foreach ($requests as [$method, $url, $headers, $body, $h2]) {
    echo "$method $url" . ($h2 ? ' (HTTP/2)' : '') . "\n";
    foreach ($headers as $k => $v) {
        echo "  $k: $v\n";
    }
    if (str_contains($url, 'oauth2')) {
        parse_str($body, $form);
        echo '  grant_type=', $form['grant_type'], "\n";
        $jwt = $form['assertion'];
        echo '  assertion sha1 ', sha1($jwt), ', claims ', json_encode(Jwt::decode($jwt, (string)file_get_contents(__DIR__ . '/keys/rsa.pub'), 'RS256', 1700000000)), "\n";
    } else {
        echo "  $body\n";
    }
}
echo 'fcm-token-b still registered: ', var_export(in_array('fcm-token-b', array_column(Push::devices(), 'token'), true), true), "\n";
$requests = [];
Clock::travel(600);
Push::send('fcm-token-a', body: 'token cached');
echo 'requests with a cached access token: ', count($requests), "\n";
Clock::travel(3000);
$requests = [];
Push::send('fcm-token-a', body: 'token refreshed');
echo 'requests after it expired: ', count($requests), "\n";

section('APNs (fake transport)');
Push::$fcm = null; // without FCM, iOS tokens go to APNs directly
Push::apns(keyId: 'KEY123', teamId: 'TEAM42', key: __DIR__ . '/keys/ec.pem', bundleId: 'com.example.tasks', production: false);
$requests = [];
echo json_encode(Push::send(str_repeat('ab', 32), title: 'Hi iPhone', body: 'from APNs', data: ['id' => 9], platform: 'ios', options: ['badge' => 1, 'collapse' => 'task-9'])), "\n";
echo json_encode(Push::send(str_repeat('cd', 32), body: 'gone', platform: 'ios')), "\n";
Push::send(str_repeat('ab', 32), data: ['sync' => 1], platform: 'ios'); // silent
foreach ($requests as [$method, $url, $headers, $body, $h2]) {
    echo "$method $url" . ($h2 ? ' (HTTP/2)' : '') . "\n";
    $claims = Jwt::decode(substr($headers['authorization'], 7), (string)file_get_contents(__DIR__ . '/keys/ec.pub'), 'ES256', Clock::now());
    echo '  authorization: bearer <ES256 JWT, verified: ' . json_encode($claims) . ">\n";
    unset($headers['authorization']);
    foreach ($headers as $k => $v) {
        echo "  $k: $v\n";
    }
    echo "  $body\n";
}
echo 'one provider token reused: ', var_export(count(array_unique(array_map(fn ($r) => $r[2]['authorization'], $requests))) === 1, true), "\n";
Push::$transport = null;
Push::$apns = null;

section('device routes');
Push::fake();
$server = new Server(log: false);
Push::routes($server, '/api/devices', user: fn (Request $r) => 'u-' . ($r->header('x-user') ?? '?'));
foreach ([['POST', ['token' => 'new-device', 'platform' => 'web']], ['POST', ['token' => '', 'platform' => 'web']],
          ['POST', ['token' => 'x', 'platform' => 'symbian']], ['DELETE', ['token' => 'fcm-token-a']]] as [$m, $data]) {
    $res = $server->handle(new Request($m, '/api/devices', [], ['content-type' => 'application/json', 'x-user' => '5'], json_encode($data)));
    echo rtrim("$m {$res->status} {$res->body}"), "\n";
}
echo json_encode(Push::devices()), "\n";
echo json_encode(Push::devices('u-5')), "\n";

// ---------------------------------------------------------------- local notifications
section('notify()');
putenv('PHPN_NOTIFY=log'); // to stderr, on every platform
var_dump(notify('Reminder', 'Buy bread at 18:00', 5));
putenv('PHPN_NOTIFY=off');
var_dump(notify('Muted'));
