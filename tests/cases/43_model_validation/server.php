<?php

use App\Controllers\TaskController;
use Phpn\Server;

$server = new Server(db: getenv('PHPN_TEST_DB') ?: 'sqlite::memory:', log: false);

$server->post('/projects/{project}/tasks', [TaskController::class, 'store']);
$server->get('/tasks/{id}', [TaskController::class, 'show']);
$server->get('/find/{task}', [TaskController::class, 'find']);
$server->put('/tasks/{task}', [TaskController::class, 'update']);

$server->run();
