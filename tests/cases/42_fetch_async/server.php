<?php
// The HTTP server for test.php (run by tests/run.php with real PHP: php server.php <port>): answers many
// connections at once — GET /slow?ms=N&id=X replies after N ms, so concurrent requests can be timed.

$port = (int)$argv[1];
$srv = stream_socket_server("tcp://127.0.0.1:$port", $en, $es);
if (!$srv) {
    exit(1);
}
stream_set_blocking($srv, false);
$conns = []; // id => ['s' => socket, 'buf' => request bytes, 'at' => reply time, 'out' => reply]
$next = 0;

function respond(int $status, mixed $data, string $type = 'application/json'): string
{
    $body = is_string($data) ? $data : json_encode($data, JSON_UNESCAPED_UNICODE);
    $text = [200 => 'OK', 201 => 'Created', 404 => 'Not Found', 500 => 'Internal Server Error'][$status] ?? 'OK';
    return "HTTP/1.1 $status $text\r\nContent-Type: $type\r\nContent-Length: " . strlen($body) . "\r\nConnection: close\r\n"
        . "Access-Control-Allow-Origin: *\r\n\r\n$body";
}

/** a complete request -> [delay (s), reply]; null — not complete yet */
function handle(string $buf): ?array
{
    $p = strpos($buf, "\r\n\r\n");
    if ($p === false) {
        return null;
    }
    $head = substr($buf, 0, $p);
    $len = preg_match('/^content-length:\s*(\d+)/mi', $head, $m) ? (int)$m[1] : 0;
    if (strlen($buf) < $p + 4 + $len) {
        return null;
    }
    $body = substr($buf, $p + 4, $len);
    [$method, $uri] = explode(' ', strtok($head, "\r\n")) + ['', '/'];
    $path = (string)parse_url($uri, PHP_URL_PATH);
    parse_str((string)parse_url($uri, PHP_URL_QUERY), $q);
    return match (true) {
        $path === '/slow' => [(int)($q['ms'] ?? 0) / 1000, respond(200, ['id' => $q['id'] ?? '', 'ms' => (int)($q['ms'] ?? 0)])],
        $path === '/fail' => [0.05, respond(500, ['error' => 'Server exploded'])],
        $path === '/echo' && $method === 'POST' => [0, respond(201, ['got' => json_decode($body, true), 'method' => $method])],
        default => [0, respond(404, ['error' => 'Not found'])],
    };
}

while (true) {
    $r = [$srv];
    foreach ($conns as $c) {
        if ($c['out'] === null) {
            $r[] = $c['s'];
        }
    }
    $w = $e = null;
    $wait = 20000;
    $now = microtime(true);
    foreach ($conns as $c) {
        if ($c['out'] !== null) {
            $wait = min($wait, max(0, (int)(($c['at'] - $now) * 1e6)));
        }
    }
    if (@stream_select($r, $w, $e, 0, $wait) > 0) {
        foreach ($r as $s) {
            if ($s === $srv) {
                $c = @stream_socket_accept($srv, 0);
                if ($c) {
                    $conns[++$next] = ['s' => $c, 'buf' => '', 'at' => 0, 'out' => null];
                }
                continue;
            }
            foreach ($conns as $id => $c) {
                if ($c['s'] === $s) {
                    $chunk = fread($s, 65536);
                    if ($chunk === '' || $chunk === false) {
                        fclose($s);
                        unset($conns[$id]);
                        break;
                    }
                    $conns[$id]['buf'] .= $chunk;
                    if (($h = handle($conns[$id]['buf'])) !== null) {
                        $conns[$id]['at'] = microtime(true) + $h[0];
                        $conns[$id]['out'] = $h[1];
                    }
                    break;
                }
            }
        }
    }
    $now = microtime(true);
    foreach ($conns as $id => $c) {
        if ($c['out'] !== null && $now >= $c['at']) {
            @fwrite($c['s'], $c['out']);
            @fclose($c['s']);
            unset($conns[$id]);
        }
    }
}
