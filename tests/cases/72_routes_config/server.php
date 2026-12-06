<?php
// routes live in routes/web.php and routes/api.php (picked up by convention); server.php wires the middleware

use App\Http\Middleware\AddHeader;
use App\Http\Middleware\EnsureRole;
use Phpn\Server;

$server = new Server(port: 8080, log: false);
$server->middleware(AddHeader::class);              // global
$server->alias('role', EnsureRole::class);          // 'role:admin'
$server->middlewareGroup('api', ['throttle:5,1,api']);
$server->health();

// routes can still be declared here too
$server->get('/legacy', fn (): string => 'legacy page')->name('legacy');

$server->run();
