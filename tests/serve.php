<?php
// tests/run.php helper: php -S 127.0.0.1:$port $router (a script named *router.php), otherwise php $script $port —
// or, with PHPN_TEST_SERVER_BIN, that compiled program (a phpn server, PORT=$port, in the folder of $router).
// Going offline for a moment, two ways:
//   - timed: the server creates the "$restart" file; it is stopped, then started again 1.5 s later;
//   - controlled (deterministic): the test sends GET /down to the control port ($PHPN_TEST_CONTROL) — the reply comes
//     once the server is stopped and its port refuses connections; GET /up starts it again and replies once it
//     accepts connections. Nothing happens on a timer, so a slow client (wine, qemu) sees the same sequence.
//   php tests/serve.php <port> <router.php|script.php> <restart-flag-file> [<control-port>]

[, $port, $router, $flag] = $argv;
$controlPort = (int)($argv[4] ?? 0);
$cmd = str_ends_with($router, 'router.php') ? [PHP_BINARY, '-S', "127.0.0.1:$port", $router] : [PHP_BINARY, $router, $port];
if (($bin = getenv('PHPN_TEST_SERVER_BIN')) !== false && $bin !== '') {
    // "phpn-test: phpn-server": the server is the compiled program (PORT in its environment), run in the router's folder
    putenv("PORT=$port");
    $cmd = array_merge(json_decode((string)getenv('PHPN_TEST_SERVER_RUNNER'), true) ?: [], [$bin]);
}
$start = fn () => proc_open($cmd,
    [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, dirname($router));
$stop = function ($p): void {
    proc_terminate($p);
    proc_close($p);
};
/** whether the server's port accepts connections now */
$accepting = function () use ($port): bool {
    $c = @stream_socket_client("tcp://127.0.0.1:$port", $en, $es, 0.2);
    if ($c) {
        fclose($c);
        return true;
    }
    return false;
};
/** waits (up to $max s) until the port accepts connections ($want = true) or refuses them */
$waitPort = function (bool $want, float $max = 10.0) use ($accepting): bool {
    $t = microtime(true);
    while ($accepting() !== $want) {
        if (microtime(true) - $t > $max) {
            return false;
        }
        usleep(20000);
    }
    return true;
};
$child = $start();
$up = true;
if (function_exists('pcntl_async_signals')) {
    pcntl_async_signals(true);
    $quit = function () use (&$child, &$up, $stop): void {
        if ($up) {
            $stop($child);
        }
        exit(0);
    };
    pcntl_signal(SIGTERM, $quit);
    pcntl_signal(SIGINT, $quit);
}
$control = $controlPort > 0 ? stream_socket_server("tcp://127.0.0.1:$controlPort", $en, $es) : false;

/** one control request: GET /down or GET /up, answered with JSON once the state is reached */
$serveControl = function ($conn) use (&$child, &$up, $start, $stop, $waitPort): void {
    stream_set_timeout($conn, 5);
    $req = '';
    while (!str_contains($req, "\r\n\r\n") && !feof($conn) && strlen($req) < 65536) {
        $chunk = fread($conn, 4096);
        if ($chunk === false || $chunk === '') {
            break;
        }
        $req .= $chunk;
    }
    $path = preg_match('#^[A-Z]+ (\S+)#', $req, $m) ? parse_url($m[1], PHP_URL_PATH) : '';
    $ok = true;
    if ($path === '/down') {
        if ($up) {
            $stop($child);
            $up = false;
        }
        $ok = $waitPort(false);
    } elseif ($path === '/up') {
        if (!$up) {
            $child = $start();
            $up = true;
        }
        $ok = $waitPort(true);
    } else {
        $ok = false;
    }
    $body = json_encode(['path' => $path, 'ok' => $ok, 'up' => $up]);
    $status = $ok ? '200 OK' : '500 Internal Server Error';
    fwrite($conn, "HTTP/1.1 $status\r\nContent-Type: application/json\r\nContent-Length: " . strlen($body) .
        "\r\nConnection: close\r\n\r\n$body");
    // a server started meanwhile inherited this connection: shut it down, so the client sees the end of the reply
    stream_socket_shutdown($conn, STREAM_SHUT_RDWR);
    fclose($conn);
};

while (true) {
    if ($control) {
        $r = [$control];
        $w = $e = null;
        if (@stream_select($r, $w, $e, 0, 20000) > 0 && ($conn = @stream_socket_accept($control, 0))) {
            $serveControl($conn);
        }
    } else {
        usleep(20000);
    }
    if ($up && is_file($flag)) {
        usleep(200000); // the router finishes its reply first
        unlink($flag);
        $stop($child);
        usleep(1300000);
        $child = $start();
    }
}
