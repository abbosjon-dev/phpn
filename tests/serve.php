<?php
// tests/run.php helper: php -S 127.0.0.1:$port $router (a script named *router.php), otherwise php $script $port;
// restarted on request — a test goes offline for a moment by asking its server to create the "$restart" file:
// the server stops, then starts again 1.5 s later.
//   php tests/serve.php <port> <router.php|script.php> <restart-flag-file>

[, $port, $router, $flag] = $argv;
$cmd = str_ends_with($router, 'router.php') ? [PHP_BINARY, '-S', "127.0.0.1:$port", $router] : [PHP_BINARY, $router, $port];
$start = fn () => proc_open($cmd,
    [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, dirname($router));
$stop = function ($p): void {
    proc_terminate($p);
    proc_close($p);
};
$child = $start();
if (function_exists('pcntl_async_signals')) {
    pcntl_async_signals(true);
    $quit = function () use (&$child, $stop): void {
        $stop($child);
        exit(0);
    };
    pcntl_signal(SIGTERM, $quit);
    pcntl_signal(SIGINT, $quit);
}
while (true) {
    usleep(20000);
    if (is_file($flag)) {
        usleep(200000); // the router finishes its reply first
        unlink($flag);
        $stop($child);
        usleep(1300000);
        $child = $start();
    }
}
