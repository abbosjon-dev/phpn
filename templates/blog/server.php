<?php
// __APP_TITLE__ — blog server: HTML pages, admin, RSS and a JSON API.  phpn run server.php  ->  http://localhost:8080
// Routes: routes/web.php (pages, admin, RSS) and routes/api.php (JSON for the reader app) — phpn route:list

use Phpn\Server;
use Phpn\Web\Cors;

$server = new Server(port: 8080, db: 'blog.db');
$server->middleware(Cors::class); // the reader app's web build calls /api from another origin
$server->health(); // GET /up -> {"status": "ok"}: load balancers, Docker HEALTHCHECK, phpn deploy

$server->run();
