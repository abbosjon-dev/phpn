<?php
// __APP_TITLE__ — JSON API.  phpn run server.php  ->  http://localhost:8080/api
// The routes are in routes/api.php (phpn route:list). Reading is public; writing needs
// "Authorization: Bearer <API_TOKEN>" (default token: dev-token — set API_TOKEN in .env).

use Phpn\Server;
use Phpn\Web\Cors;

$server = new Server(port: 8080, db: 'api.db');
$server->middleware(Cors::class);
$server->middlewareGroup('api', []); // middleware for every route of routes/api.php, e.g. ['throttle:120,1']
$server->health(); // GET /up -> {"status": "ok"}: load balancers, Docker HEALTHCHECK, phpn deploy

$server->run();
