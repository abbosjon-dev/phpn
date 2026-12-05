<?php
// __APP_TITLE__ — chat server: rooms and messages over HTTP, live delivery over WebSocket.
// phpn run server.php  ->  http://localhost:8080, ws://localhost:8080/chat

use App\Controllers\ChatController;
use App\Controllers\PageController;
use Phpn\Http\WebSocket;
use Phpn\Server;
use Phpn\Web\Cors;

$server = new Server(port: 8080, db: 'chat.db'); // one worker: broadcast() reaches the clients of its own process
$server->middleware(Cors::class);
$server->health(); // GET /up -> {"status": "ok"}: load balancers, Docker HEALTHCHECK, phpn deploy

$server->group('/api', function (Server $s) {
    $s->get('/rooms', [ChatController::class, 'rooms']);
    $s->post('/rooms', [ChatController::class, 'createRoom']);
    $s->get('/rooms/{room}/messages', [ChatController::class, 'messages']);
    $s->post('/rooms/{room}/messages', [ChatController::class, 'post']);
});

// clients send {"type": "message", "room": 1, "author": "Ann", "text": "Hi"}; everyone gets the stored message
$server->ws('/chat', function (WebSocket $ws, string $frame) {
    $result = ChatController::receive($frame);
    if ($result['type'] === 'error') {
        $ws->send(json_encode($result));
    }
});

$server->get('/', [PageController::class, 'home']);

$server->run();
