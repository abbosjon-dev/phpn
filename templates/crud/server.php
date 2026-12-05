<?php
// __APP_TITLE__ — JSON API for the admin app.  phpn run server.php  ->  http://localhost:8080/api/...
// phpn make:crud adds each resource's routes at the marker below.

use App\Controllers\HomeController;
use Phpn\Server;
use Phpn\Web\Cors;

$server = new Server(port: 8080, db: 'admin.db');
$server->middleware(Cors::class); // the web build of the app calls the API from another origin
$server->health(); // GET /up -> {"status": "ok"}: load balancers, Docker HEALTHCHECK, phpn deploy

$server->group('/api', function (Server $s) {
    // phpn make:crud: api routes
});

$server->get('/', [HomeController::class, 'index']);

$server->run();
