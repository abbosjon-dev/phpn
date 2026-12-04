<?php

use App\Controllers\KitobController;
use App\Http\Kalit;
use Phpn\Server;
use Phpn\Web\Cors;

$server = new Server(port: 8080, db: 'sqlite::memory:', log: false);
$server->middleware(Cors::class);

$server->group('/api', function (Server $s) {
    $s->get('/kitoblar', [KitobController::class, 'royxat']);
    $s->post('/kitoblar', [KitobController::class, 'qosh']);
    $s->get('/kitoblar/{id}', [KitobController::class, 'bitta']);
    $s->patch('/kitoblar/{id}', [KitobController::class, 'oqildi']);
    $s->delete('/kitoblar/{id}', [KitobController::class, 'ochir']);
});

$server->group('/admin', function (Server $s) {
    $s->get('/statistika', [KitobController::class, 'statistika']);
}, middleware: [Kalit::class]);

$server->get('/', [KitobController::class, 'sahifa']);

$server->run();
