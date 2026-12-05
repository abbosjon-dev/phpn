<?php
// Tasks — REST API + web page.  phpn run server.php  ->  http://localhost:8080

use App\Controllers\AuthController;
use App\Controllers\PageController;
use App\Controllers\TaskController;
use App\Models\Task;
use Phpn\Http\Request;
use Phpn\Server;
use Phpn\Sync;
use Phpn\Web\Cors;

$server = new Server(port: 8080, db: 'tasks.db');
$server->middleware(Cors::class);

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
}, middleware: ['csrf']);

$server->ws('/live');
$server->get('/', [PageController::class, 'home']);

$server->run();
