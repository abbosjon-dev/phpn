<?php
// __APP_TITLE__ — chat server: rooms and messages over HTTP, live delivery over WebSocket.
// phpn run server.php  ->  http://localhost:8080, ws://localhost:8080/chat
// HTTP routes: routes/web.php and routes/api.php (phpn route:list); the WebSocket handler is below.

use App\Controllers\ChatController;
use Phpn\Http\WebSocket;
use Phpn\Server;
use Phpn\Web\Cors;

$server = new Server(port: 8080, db: 'chat.db'); // one worker: broadcast() reaches the clients of its own process
$server->middleware(Cors::class);
$server->health(); // GET /up -> {"status": "ok"}: load balancers, Docker HEALTHCHECK, phpn deploy

// clients send {"type": "message", "room": 1, "author": "Ann", "text": "Hi"}; everyone gets the stored message
$server->ws('/chat', function (WebSocket $ws, string $frame) {
    $result = ChatController::receive($frame);
    if ($result['type'] === 'error') {
        $ws->send(json_encode($result));
    }
});

$server->run();
