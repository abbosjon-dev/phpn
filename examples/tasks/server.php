<?php
// Tasks — REST API + web page.  phpn run server.php  ->  http://localhost:8080
// Routes: routes/api.php (JSON, under /api) and routes/web.php (HTML pages) — phpn route:list.
// Settings: config/*.php, values from .env (copy .env.example).

use App\Jobs\RemindDueTasks;
use App\Models\Task;
use Phpn\Http\Request;
use Phpn\Push;
use Phpn\Queue;
use Phpn\Schedule;
use Phpn\Server;
use Phpn\Sync;
use Phpn\Web\Cors;

$server = new Server(port: 8080, db: (string)config('app.database', 'tasks.db')); // PORT and PHPN_DB in the environment win
$server->middleware(Cors::class);
$server->middlewareGroup('web', ['csrf']); // every route of routes/web.php: forms carry the CSRF token ({csrf})
$server->middlewareGroup('api', []);
$server->health(); // GET /up -> {"status": "ok"}: load balancers, Docker HEALTHCHECK, phpn deploy

// offline-first sync for the app (TaskStore): GET /api/sync?since=N (pull), POST /api/sync (push), a "changed" ping on /live.
// With user accounts (tasks.user_id), each user syncs only their own tasks.
Sync::serve($server, Task::class, '/api/sync', live: '/live',
    scope: fn (Request $r): array => property_exists(Task::class, 'user_id') ? ['user_id' => auth()->id()] : []); // guests: user_id NULL

// reminders (docs/server/queue-jobs.md, scheduler.md, push.md): open tasks due today get a push notification at 09:00
// (and at once when created due today). Jobs wait in the database; this server process runs the schedule and the queue
// itself (opt-in) — or run `phpn queue:work` and `phpn schedule:run` (cron) separately. Under `phpn test` jobs run at once.
Queue::use('database');
Schedule::job(new RemindDueTasks())->dailyAt('09:00')->name('remind due tasks');
Schedule::attach($server, queue: true);
// push credentials (config/services.php): FCM — a service-account JSON file, without it pushes are printed to STDERR;
// Web Push (the browser build) and UnifiedPush (Android without Google services) — the VAPID key pair from `phpn push:vapid`
($fcm = (string)config('services.fcm.credentials', '')) !== '' ? Push::fcm($fcm) : Push::log();
if (($vapidPublic = (string)config('services.vapid.public', '')) !== '' && ($vapidPrivate = (string)config('services.vapid.private', '')) !== '') {
    Push::vapid($vapidPublic, $vapidPrivate, (string)config('services.vapid.subject', 'mailto:admin@example.com'));
}
// the app reports its device token after sign-in: POST {token, platform}, DELETE {token}. The token picks the channel
// when a reminder is sent: an APNs device token (iOS), an FCM token, or a Web Push subscription (browser, UnifiedPush)
Push::routes($server, '/api/devices');

$server->ws('/live');

$server->run();
