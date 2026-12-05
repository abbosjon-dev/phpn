<?php

use App\Controllers\AuthController;
use App\Controllers\NoteController;
use App\Controllers\PageController;
use Phpn\Auth;
use Phpn\Http\Request;
use Phpn\Middleware;
use Phpn\Server;
use Phpn\Session;

$server = new Server(db: 'sqlite::memory:', log: false);
Auth::$redirectTo = '/login';
Session::$driver = getenv('SESSION_DRIVER') ?: 'database';
Middleware::alias('admin', fn (Request $r, callable $next) => auth()->user()?->is_admin ? $next($r) : abort(403, 'Admins only'));

// API: tokens (Authorization: Bearer)
$server->group('/api', function (Server $s) {
    $s->post('/register', [AuthController::class, 'register'], middleware: 'throttle:4,1,register');
    $s->post('/login', [AuthController::class, 'login'], middleware: ['throttle:5,1,login']);
});
$server->group('/api', function (Server $s) {
    $s->get('/me', [AuthController::class, 'me']);
    $s->post('/logout', [AuthController::class, 'logout']);
    $s->get('/notes', [NoteController::class, 'index']);
    $s->post('/notes', [NoteController::class, 'store'], middleware: 'ability:notes.write');
    $s->get('/admin', [NoteController::class, 'admin'], middleware: 'admin');
}, middleware: ['auth', 'throttle:100,1']);

// web pages: session cookie + CSRF
$server->group('', function (Server $s) {
    $s->get('/login', [PageController::class, 'loginForm'], middleware: 'guest');
    $s->post('/login', [PageController::class, 'login'], middleware: 'guest');
    $s->get('/dashboard', [PageController::class, 'dashboard'], middleware: 'auth:session');
    $s->post('/logout', [PageController::class, 'logout']);
    $s->get('/counter', [PageController::class, 'counter']);
}, middleware: ['csrf']);
$server->get('/', fn () => 'home');

$server->run();
