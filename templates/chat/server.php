<?php
// __APP_TITLE__ — chat server: rooms and messages over HTTP, live updates by broadcasting.
// phpn run server.php  ->  http://localhost:8080 (a chat page for the browser), WebSocket ws://localhost:8080/app/phpn
// HTTP routes: routes/web.php and routes/api.php (phpn route:list); who may join a room: routes/channels.php.
// Events (app/Events) go to the Pusher-protocol WebSocket endpoint: the app (EchoClient), the page (/broadcasting/echo.js),
// pusher-js / Laravel Echo all connect to it. Several workers (workers: 4) share the events through a local hub.

use Phpn\Server;
use Phpn\Web\Cors;

$server = new Server(port: 8080, db: 'chat.db');
$server->middleware(Cors::class);
$server->health(); // GET /up -> {"status": "ok"}: load balancers, Docker HEALTHCHECK, phpn deploy

$server->run();
