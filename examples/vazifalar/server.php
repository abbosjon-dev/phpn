<?php
// Vazifalar — REST API + veb sahifa.  phpn run server.php  ->  http://localhost:8080

use App\Controllers\SahifaController;
use App\Controllers\VazifaController;
use Phpn\Server;
use Phpn\Web\Cors;

$server = new Server(port: 8080, db: 'vazifalar.db');
$server->middleware(Cors::class);

$server->group('/api', function (Server $s) {
    $s->get('/vazifalar', [VazifaController::class, 'index']);
    $s->post('/vazifalar', [VazifaController::class, 'store']);
    $s->get('/vazifalar/{id}', [VazifaController::class, 'show']);
    $s->patch('/vazifalar/{id}', [VazifaController::class, 'toggle']);
    $s->delete('/vazifalar/{id}', [VazifaController::class, 'destroy']);
});

$server->ws('/jonli');
$server->get('/', [SahifaController::class, 'bosh']);

$server->run();
