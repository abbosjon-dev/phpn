<?php
// phpn-test: no-web (processes are not available in WebAssembly)
// proc_open(): pipes, the exit status, proc_get_status(), the array form, environment and validation errors
$p = proc_open('echo hello', [1 => ['pipe', 'w']], $pipes);
var_dump(is_resource($p), get_resource_type($p), array_keys($pipes));
var_dump(trim(stream_get_contents($pipes[1])));
fclose($pipes[1]);
var_dump(proc_close($p));

// a command that copies its input (cat; more under Windows)
$p = proc_open(PHP_OS_FAMILY === 'Windows' ? 'more' : 'cat', [0 => ['pipe', 'r'], 1 => ['pipe', 'w']], $pipes);
fwrite($pipes[0], "pear\napple\nfig\n");
fclose($pipes[0]);
var_dump(preg_split('/\R/', trim(stream_get_contents($pipes[1]))));
fclose($pipes[1]);
var_dump(proc_close($p));

$p = proc_open('exit 3', [], $pipes);
do {
    $st = proc_get_status($p);
} while ($st['running']);
var_dump(array_keys($st), $st['command'], $st['exitcode'], $st['signaled']);
var_dump(proc_get_status($p)['exitcode']); // ('cached' is false on Windows, as PHP's)
proc_close($p);

foreach ([
    fn () => proc_open('', [], $pipes),
    fn () => proc_open([], [], $pipes),
    fn () => proc_open('x', ['a' => ['pipe', 'r']], $pipes),
    fn () => proc_open('x', [['pipe']], $pipes),
    fn () => proc_open('x', [['nope', 'r']], $pipes),
    fn () => proc_open('x', [5], $pipes),
] as $f) {
    try {
        $f();
    } catch (Throwable $e) {
        echo get_class($e), ': ', $e->getMessage(), "\n";
    }
}
