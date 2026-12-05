<?php
// Tasks — REST API + web page.  phpn run server.php  ->  http://localhost:8080

use App\Controllers\AccountController;
use App\Controllers\AuthController;
use App\Controllers\PageController;
use App\Controllers\TaskController;
use App\Models\Task;
use App\Jobs\RemindDueTasks;
use Phpn\Http\Request;
use Phpn\Push;
use Phpn\Queue;
use Phpn\Schedule;
use Phpn\Server;
use Phpn\Sync;
use Phpn\Web\Cors;

$server = new Server(port: 8080, db: 'tasks.db');
$server->middleware(Cors::class);
$server->health(); // GET /up -> {"status": "ok"}: load balancers, Docker HEALTHCHECK, phpn deploy

$server->group('/api', function (Server $s) {
    $s->get('/tasks', [TaskController::class, 'index']);
    $s->post('/tasks', [TaskController::class, 'store']);
    $s->get('/tasks/{task}', [TaskController::class, 'show']);
    $s->put('/tasks/{task}', [TaskController::class, 'update']);
    $s->patch('/tasks/{task}', [TaskController::class, 'toggle']);
    $s->delete('/tasks/{task}', [TaskController::class, 'destroy']);
});

// offline-first sync for the app (TaskStore): GET /api/sync?since=N (pull), POST /api/sync (push), a "changed" ping on /live.
// With user accounts (tasks.user_id), each user syncs only their own tasks.
Sync::serve($server, Task::class, '/api/sync', live: '/live',
    scope: fn (Request $r): array => property_exists(Task::class, 'user_id') ? ['user_id' => auth()->id()] : []); // guests: user_id NULL

// accounts (docs/server/auth.md): the app gets an API token (Authorization: Bearer), the web page a session cookie
$server->group('/api', function (Server $s) {
    $s->post('/register', [AuthController::class, 'register']);
    $s->post('/login', [AuthController::class, 'login']);
}, middleware: ['throttle:10,1,login']);
$server->get('/api/me', [AuthController::class, 'me'], middleware: 'auth');
$server->post('/api/logout', [AuthController::class, 'logout'], middleware: 'auth');
$server->group('', function (Server $s) {
    $s->get('/login', [PageController::class, 'loginForm'], middleware: 'guest');
    $s->post('/login', [PageController::class, 'login'], middleware: ['guest', 'throttle:10,1,login']);
    $s->post('/logout', [PageController::class, 'logout']);
    // forgotten password (an e-mailed link) and the two-factor step of the login
    $s->get('/forgot-password', [AccountController::class, 'forgotForm'], middleware: 'guest');
    $s->post('/forgot-password', [AccountController::class, 'sendLink'], middleware: ['guest', 'throttle:5,1,forgot']);
    $s->get('/reset-password', [AccountController::class, 'resetForm'], middleware: 'guest');
    $s->post('/reset-password', [AccountController::class, 'resetPassword'], middleware: ['guest', 'throttle:10,1,reset']);
    $s->get('/two-factor', [AccountController::class, 'challengeForm'], middleware: 'guest');
    $s->post('/two-factor', [AccountController::class, 'challenge'], middleware: ['guest', 'throttle:10,1,two-factor']);
}, middleware: ['csrf']);
// the same for the app (JSON); two-factor setup for signed-in users
$server->group('/api', function (Server $s) {
    $s->post('/forgot-password', [AccountController::class, 'forgot']);
    $s->post('/reset-password', [AccountController::class, 'reset']);
}, middleware: ['throttle:10,1,password']);
$server->group('/api/two-factor', function (Server $s) {
    $s->post('', [AccountController::class, 'enableTwoFactor']);
    $s->post('/confirm', [AccountController::class, 'confirmTwoFactor']);
    $s->delete('', [AccountController::class, 'disableTwoFactor'], middleware: '2fa');
}, middleware: ['auth']);

// reminders (docs/server/queue-jobs.md, scheduler.md, push.md): open tasks due today get a push notification at 09:00
// (and at once when created due today). Jobs wait in the database; this server process runs the schedule and the queue
// itself (opt-in) — or run `phpn queue:work` and `phpn schedule:run` (cron) separately. Under `phpn test` jobs run at once.
Queue::use('database');
Schedule::job(new RemindDueTasks())->dailyAt('09:00')->name('remind due tasks');
Schedule::attach($server, queue: true);
// FCM credentials (a service-account JSON file) in FCM_CREDENTIALS; without them pushes are printed to STDERR
($fcm = getenv('FCM_CREDENTIALS')) ? Push::fcm($fcm) : Push::log();
// Web Push (the browser build) and UnifiedPush (Android without Google services): the VAPID key pair from
// `phpn push:vapid`; the app asks for the public key (GET /api/push/key) before it subscribes
if (($vapidPublic = getenv('VAPID_PUBLIC_KEY')) && ($vapidPrivate = getenv('VAPID_PRIVATE_KEY'))) {
    Push::vapid($vapidPublic, $vapidPrivate, getenv('VAPID_SUBJECT') ?: 'mailto:admin@example.com');
}
$server->get('/api/push/key', fn (): array => ['publicKey' => Push::$vapid !== null ? \Phpn\Jwt::b64(Push::$vapid['publicKey']) : '']);
// the app reports its device token after sign-in: POST {token, platform}, DELETE {token}. The token picks the channel
// when a reminder is sent: an APNs device token (iOS), an FCM token, or a Web Push subscription (browser, UnifiedPush)
Push::routes($server, '/api/devices');

$server->ws('/live');
$server->get('/', [PageController::class, 'home']);

$server->run();
