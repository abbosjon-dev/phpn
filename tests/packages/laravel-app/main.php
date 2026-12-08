<?php
// A small Laravel application (illuminate/routing, http, database, view, validation) built with phpn
// (tests/packages.php, docs/language/laravel-compat.md).
//
// phpn build main.php -o blog   (not -o app: app/ is the application's directory)
//   ./blog                boots the app and sends it a list of requests in-process; the output must match PHP's
//   ./blog serve [port]   serves it over HTTP (a small single-process server)
//   ./blog bench [n]      n in-process requests per route, timed

use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

require __DIR__ . '/vendor/autoload.php';

Carbon::setTestNow(Carbon::create(2024, 5, 20, 12, 0, 0, 'UTC'));
$started = hrtime(true);
/** @var App\Http\Kernel $kernel */
$kernel = require __DIR__ . '/bootstrap/app.php';
$bootMs = (hrtime(true) - $started) / 1e6;

function send(App\Http\Kernel $kernel, string $method, string $uri, array $data = [], array $headers = []): Symfony\Component\HttpFoundation\Response
{
    $server = [];
    foreach ($headers as $k => $v) {
        $server['HTTP_' . strtoupper(str_replace('-', '_', $k))] = $v;
    }
    $content = null;
    if ($method !== 'GET' && $data) {
        $server['CONTENT_TYPE'] = 'application/json';
        $content = json_encode($data);
        $data = [];
    }
    return $kernel->handle(Request::create($uri, $method, $data, [], [], $server, $content));
}

$mode = $argv[1] ?? 'test';

if ($mode === 'serve') {
    $port = (int)($argv[2] ?? 8080);
    $sock = stream_socket_server("tcp://127.0.0.1:$port", $errno, $errstr);
    if (!$sock) {
        fwrite(STDERR, "cannot listen on $port: $errstr\n");
        exit(1);
    }
    fwrite(STDERR, sprintf("booted in %.1f ms, listening on http://127.0.0.1:%d\n", $bootMs, $port));
    while ($conn = @stream_socket_accept($sock, -1)) {
        $head = '';
        while (!str_contains($head, "\r\n\r\n") && ($chunk = fread($conn, 8192)) !== false && $chunk !== '') {
            $head .= $chunk;
        }
        [$head, $body] = explode("\r\n\r\n", $head, 2) + ['', ''];
        $lines = explode("\r\n", $head);
        [$method, $uri] = explode(' ', array_shift($lines)) + ['GET', '/'];
        $headers = [];
        foreach ($lines as $l) {
            [$k, $v] = explode(':', $l, 2) + ['', ''];
            $headers[strtolower(trim($k))] = trim($v);
        }
        $len = (int)($headers['content-length'] ?? 0);
        while (strlen($body) < $len && ($chunk = fread($conn, $len - strlen($body))) !== false && $chunk !== '') {
            $body .= $chunk;
        }
        $server = ['REMOTE_ADDR' => '127.0.0.1'];
        foreach ($headers as $k => $v) {
            $server[$k === 'content-type' ? 'CONTENT_TYPE' : 'HTTP_' . strtoupper(str_replace('-', '_', $k))] = $v;
        }
        $response = $kernel->handle(Request::create($uri, $method, [], [], [], $server, $body));
        $content = $response->getContent();
        $out = sprintf("HTTP/1.1 %d %s\r\n", $response->getStatusCode(), Symfony\Component\HttpFoundation\Response::$statusTexts[$response->getStatusCode()] ?? '');
        foreach ($response->headers->allPreserveCaseWithoutCookies() as $name => $values) {
            foreach ($values as $v) {
                $out .= "$name: $v\r\n";
            }
        }
        $out .= 'Content-Length: ' . strlen($content) . "\r\nConnection: close\r\n\r\n" . $content;
        fwrite($conn, $out);
        fclose($conn);
    }
    exit(0);
}

$requests = [
    ['GET', '/'],
    ['GET', '/?flash=Saved+%3Cok%3E'],
    ['GET', '/posts/2'],
    ['GET', '/posts/999'],
    ['GET', '/posts/abc'],
    ['GET', '/hello'],
    ['GET', '/hello/W%C3%B6rld%20%26%20co'],
    ['GET', '/home'],
    ['GET', '/api/users/1'],
    ['GET', '/api/users/3'],
    ['GET', '/api/stats'],
    ['GET', '/api/posts'],
    ['GET', '/api/posts?min_views=20&limit=2'],
    ['GET', '/api/admins/1'],
    ['GET', '/api/admins/2'],
    ['POST', '/api/users/2/posts', ['title' => 'New ideas', 'body' => 'Compilers are fun.', 'status' => 'published', 'published_at' => '2024-05-01', 'tags' => ['a', 'b']]],
    ['POST', '/api/users/2/posts', ['title' => 'New ideas', 'body' => 'Compilers are fun.', 'status' => 'draft'], ['X-Token' => 'secret']],
    ['POST', '/api/users/2/posts', ['title' => 'buy spam now', 'body' => 'x', 'status' => 'live', 'tags' => ['a', 'a']], ['X-Token' => 'secret']],
    ['POST', '/api/users/1/posts', ['title' => 'Late', 'body' => 'Long enough', 'status' => 'published'], ['X-Token' => 'secret']],
    ['PATCH', '/api/posts/1', ['title' => 'Renamed'], ['X-Token' => 'secret']],
    ['DELETE', '/api/posts/2', [], ['X-Token' => 'secret']],
    ['GET', '/api/posts/2'],
    ['DELETE', '/api/posts/2', [], ['X-Token' => 'secret']],
    ['GET', '/api/routes'],
    ['GET', '/boom'],
    ['PUT', '/'],
    ['GET', '/nope'],
];

if ($mode === 'bench') {
    $n = (int)($argv[2] ?? 200);
    foreach ([['GET', '/'], ['GET', '/posts/1'], ['GET', '/api/users/1'], ['GET', '/api/posts'], ['GET', '/hello/x']] as [$m, $u]) {
        send($kernel, $m, $u);
        $t = hrtime(true);
        for ($i = 0; $i < $n; $i++) {
            send($kernel, $m, $u);
        }
        $ms = (hrtime(true) - $t) / 1e6;
        printf("%-6s %-16s %8.3f ms/req %8.0f req/s\n", $m, $u, $ms / $n, $n * 1000 / $ms);
    }
    printf("boot %.1f ms\n", $bootMs);
    exit(0);
}

foreach ($requests as $r) {
    [$method, $uri] = $r;
    $response = send($kernel, $method, $uri, $r[2] ?? [], $r[3] ?? []);
    echo "=== $method $uri -> ", $response->getStatusCode(), ' ', $response->headers->get('Content-Type'), ' [', $response->headers->get('X-App'), ']',
        $response->isRedirect() ? ' -> ' . $response->headers->get('Location') : '', "\n";
    echo rtrim((string)$response->getContent()), "\n";
}
$handler = Illuminate\Container\Container::getInstance()->make(Illuminate\Contracts\Debug\ExceptionHandler::class);
echo 'reported: ', implode(', ', $handler->reported), "\n";
echo 'queries: ', count(App\Models\User::all()), ' users, ', App\Models\Post::count(), ' posts, ', App\Models\Comment::count(), " comments\n";
