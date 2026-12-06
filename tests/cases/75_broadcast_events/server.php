<?php

use App\Events\TaskAssigned;
use App\Models\Task;
use Phpn\Http\Request;
use Phpn\Server;

$server = new Server(db: 'sqlite::memory:', log: false);

$server->post('/api/tasks', function (Request $r) {
    return Task::create(['user_id' => auth()->id(), 'title' => (string)$r->input('title')]);
}, middleware: 'auth');
$server->post('/api/tasks/{id}/assign', function (Request $r) {
    $task = Task::find((int)$r->params['id']) ?? abort(404);
    broadcast(new TaskAssigned($task, auth()->user()->name))->toOthers();
    return ['ok' => true];
}, middleware: 'auth');

$server->run();
