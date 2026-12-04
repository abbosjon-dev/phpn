<?php
// Tasks — REST API + web page.  phpn run server.php  ->  http://localhost:8080

use App\Controllers\PageController;
use App\Controllers\TaskController;
use Phpn\Server;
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

$server->ws('/live');
$server->get('/', [PageController::class, 'home']);

$server->run();
