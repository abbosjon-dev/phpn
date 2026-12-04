<?php

use App\Controllers\BookController;
use App\Http\ApiKey;
use Phpn\Server;
use Phpn\Web\Cors;

$server = new Server(port: 8080, db: 'sqlite::memory:', log: false);
$server->middleware(Cors::class);

$server->group('/api', function (Server $s) {
    $s->get('/books', [BookController::class, 'index']);
    $s->post('/books', [BookController::class, 'store']);
    $s->get('/books/{id}', [BookController::class, 'show']);
    $s->patch('/books/{id}', [BookController::class, 'toggleFinished']);
    $s->delete('/books/{id}', [BookController::class, 'destroy']);
});

$server->group('/admin', function (Server $s) {
    $s->get('/stats', [BookController::class, 'stats']);
}, middleware: [ApiKey::class]);

$server->get('/', [BookController::class, 'home']);

$server->run();
