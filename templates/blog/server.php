<?php
// __APP_TITLE__ — blog server: HTML pages, admin, RSS and a JSON API.  phpn run server.php  ->  http://localhost:8080

use App\Controllers\AdminController;
use App\Controllers\ApiController;
use App\Controllers\BlogController;
use App\Controllers\FeedController;
use App\Http\AdminAuth;
use Phpn\Server;
use Phpn\Web\Cors;

$server = new Server(port: 8080, db: 'blog.db');
$server->middleware(Cors::class); // the reader app's web build calls /api from another origin
$server->health(); // GET /up -> {"status": "ok"}: load balancers, Docker HEALTHCHECK, phpn deploy

$server->get('/', [BlogController::class, 'index']);
$server->get('/posts/{slug}', [BlogController::class, 'show']);
$server->post('/posts/{slug}/comments', [BlogController::class, 'comment']);
$server->get('/tags/{slug}', [BlogController::class, 'tag']);
$server->get('/feed.xml', [FeedController::class, 'rss']);

$server->group('/admin', function (Server $s) {
    $s->get('', [AdminController::class, 'index']);
    $s->get('/posts/new', [AdminController::class, 'create']);
    $s->post('/posts', [AdminController::class, 'store']);
    $s->get('/posts/{post}/edit', [AdminController::class, 'edit']);
    $s->post('/posts/{post}', [AdminController::class, 'update']);
    $s->post('/posts/{post}/delete', [AdminController::class, 'destroy']);
}, middleware: [AdminAuth::class]);

// JSON for the reader app (main.php)
$server->group('/api', function (Server $s) {
    $s->get('/posts', [ApiController::class, 'posts']);
    $s->get('/posts/{slug}', [ApiController::class, 'post']);
    $s->post('/posts/{slug}/comments', [ApiController::class, 'comment']);
    $s->get('/tags', [ApiController::class, 'tags']);
});

$server->run();
