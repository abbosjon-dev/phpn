<?php
// The HTTP server for test.php, run by tests/run.php with real PHP: php -S 127.0.0.1:$port router.php
// (works for every target, the web one included: there the client is the browser fetch() API under node).
// State lives in a JSON file, since php -S keeps nothing between requests.

$state = getenv('PHPN_TEST_STATE');
$tasks = is_file($state) ? json_decode(file_get_contents($state), true) : [['id' => 1, 'text' => 'Buy bread']];
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$method = $_SERVER['REQUEST_METHOD'];
$in = json_decode((string)file_get_contents('php://input'), true);

function reply(int $status, mixed $data): void
{
    http_response_code($status);
    header('Content-Type: application/json');
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
}

if ($path === '/__restart') {
    // goes offline for a moment: tests/serve.php stops this server and starts it again ~1.5 s later
    touch(getenv('PHPN_TEST_RESTART'));
    reply(200, ['restarting' => true]);
} elseif ($path === '/api/tasks' && $method === 'GET') {
    reply(200, ['tasks' => array_column($tasks, 'text'), 'q' => $_GET['q'] ?? null]);
} elseif ($path === '/api/tasks' && $method === 'POST') {
    $text = (string)($in['text'] ?? '');
    if (mb_strlen($text) < 3) {
        reply(422, ['error' => 'Validation failed', 'errors' => ['text' => 'text must be at least 3 characters']]);
    } else {
        $t = ['id' => count($tasks) + 1, 'text' => $text];
        $tasks[] = $t;
        file_put_contents($state, json_encode($tasks));
        reply(201, $t + ['agent' => isset($_SERVER['HTTP_AUTHORIZATION']) ? 'auth' : 'anon']);
    }
} elseif (preg_match('#^/api/tasks/(\d+)$#', $path, $m) && $method === 'DELETE') {
    http_response_code(204);
} elseif ($path === '/bytes') {
    header('Content-Type: application/octet-stream');
    header('X-Count: 256');
    echo implode('', array_map('chr', range(0, 255)));
} elseif ($path === '/hello') {
    header('Content-Type: text/plain; charset=utf-8');
    echo 'plain text ✓';
} else {
    reply(404, ['error' => 'Not found']);
}
