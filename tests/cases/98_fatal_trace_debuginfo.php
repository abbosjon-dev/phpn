<?php
// phpn-test: stderr
// a fatal error raised inside a builtin (var_dump() of an object whose __debugInfo() returns no array): the builtin
// is the innermost frame of the trace; output buffers are flushed before the shutdown functions' output
class Odd
{
    public function __debugInfo()
    {
        return 42;
    }
}

function show(mixed $v): void
{
    var_dump($v);
}

register_shutdown_function(function () {
    $e = error_get_last();
    echo "shutdown: ", $e['message'], " (", count($e['trace'] ?? []), " frames)\n";
});
ob_start();
echo "buffered\n";
$f = function (object $o) {
    show($o);
};
$f(new Odd());
