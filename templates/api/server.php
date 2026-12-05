<?php
// __APP_TITLE__ — JSON API.  phpn run server.php  ->  http://localhost:8080/api
// Reading is public; writing needs "Authorization: Bearer <API_TOKEN>" (default token: dev-token).

use App\Controllers\InfoController;
use App\Controllers\ProjectController;
use App\Controllers\TaskController;
use App\Http\RequireToken;
use Phpn\Server;
use Phpn\Web\Cors;

$server = new Server(port: 8080, db: 'api.db');
$server->middleware(Cors::class);
$server->health(); // GET /up -> {"status": "ok"}: load balancers, Docker HEALTHCHECK, phpn deploy

$server->get('/api', [InfoController::class, 'index']);

$server->group('/api', function (Server $s) {
    $s->get('/projects', [ProjectController::class, 'index']);
    $s->get('/projects/{project}', [ProjectController::class, 'show']);
    $s->get('/projects/{project}/tasks', [TaskController::class, 'index']);
    $s->get('/tasks/{task}', [TaskController::class, 'show']);
});

$server->group('/api', function (Server $s) {
    $s->post('/projects', [ProjectController::class, 'store']);
    $s->patch('/projects/{project}', [ProjectController::class, 'update']);
    $s->delete('/projects/{project}', [ProjectController::class, 'destroy']);
    $s->post('/projects/{project}/tasks', [TaskController::class, 'store']);
    $s->patch('/tasks/{task}', [TaskController::class, 'update']);
    $s->delete('/tasks/{task}', [TaskController::class, 'destroy']);
}, middleware: [RequireToken::class]);

$server->run();
