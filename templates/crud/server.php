<?php
// __APP_TITLE__ — JSON API for the admin app.  phpn run server.php  ->  http://localhost:8080/api/...
// Routes: routes/api.php (phpn make:crud adds each resource there) and routes/web.php — phpn route:list

use Phpn\Server;
use Phpn\Web\Cors;

$server = new Server(port: 8080, db: 'admin.db');
$server->middleware(Cors::class); // the web build of the app calls the API from another origin
$server->health(); // GET /up -> {"status": "ok"}: load balancers, Docker HEALTHCHECK, phpn deploy

$server->run();
