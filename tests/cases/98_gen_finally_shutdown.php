<?php
// phpn-test: web-jspi-only (ASYNCIFY: dead wasm locals keep the dropped generators; their finally blocks run later)
// the generators and fibers still suspended at the end of the script run their pending finally blocks at shutdown
// (globals from the last to the first), and a yield there is an Error

function task(string $name) {
    try {
        try {
            echo "$name: started\n";
            yield 1;
            echo "$name: not reached\n";
        } catch (Throwable $e) {
            echo "$name: not caught\n";
        } finally {
            echo "$name: inner finally\n";
        }
    } finally {
        echo "$name: outer finally\n";
    }
}

$a = task('a');
$a->current();
$f = new Fiber(function () {
    try {
        echo "fiber: started\n";
        Fiber::suspend(1);
    } finally {
        echo "fiber: finally\n";
    }
});
$f->start();
$b = task('b');
$b->current();
$done = task('done');
foreach ($done as $v) {
}
register_shutdown_function(function () {
    echo "shutdown function\n";
});
echo "end of script\n";
