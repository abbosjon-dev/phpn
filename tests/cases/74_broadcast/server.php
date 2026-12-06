<?php
// The server of test.php: three worker processes (one on Windows), compiled by phpn and started by tests/run.php
// ("phpn-test: phpn-server"). Users come from an X-User header (1 Ann, 2 Bob) — no database needed.

use App\Events\MessageSent;
use App\Events\OrderShipped;
use App\Models\User;
use Phpn\Broadcast;
use Phpn\Http\Request;
use Phpn\Middleware;
use Phpn\Server;

$server = new Server(host: '127.0.0.1', workers: 3, log: false);
Middleware::alias('test-user', function (Request $r, callable $next) {
    $id = (int)$r->header('x-user', '0');
    if ($id > 0) {
        $u = new User();
        $u->id = $id;
        $u->name = $id === 1 ? 'Ann' : 'Bob';
        auth()->setUser($u);
    }
    return $next($r);
});
Broadcast::routes(middleware: ['test-user']);

// toOthers(): not to the client whose socket id is in the X-Socket-ID header
$server->post('/orders/{id}/ship', function (Request $r) {
    broadcast(new OrderShipped((int)$r->params['id'], 'shipped'))->toOthers();
    return ['ok' => true];
});
$server->post('/rooms/{id}/messages', function (Request $r) {
    MessageSent::broadcast((int)$r->params['id'], (string)$r->input('text'), (string)$r->input('from'));
    return ['ok' => true];
});
// an event without a class, to a public channel
$server->post('/news', function (Request $r) {
    Broadcast::on('news')->as('Published')->with(['title' => $r->input('title')])->send();
    return ['ok' => true];
});
// whether this server forked workers (Windows: one process)
$server->get('/forked', fn () => ['forked' => $server->worker > 0]);

$server->run();
