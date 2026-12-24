<?php
// phpn-test: stderr
// A fatal error is reported as PHP 8.5+ does: "in <file> on line <n>", then the stack trace (fatal_error_backtraces
// is on by default): the builtin that raised it, methods, static methods, closures, a frame called by a builtin
// ("[internal function]"); error_get_last() in a shutdown function has the trace too
register_shutdown_function(function () {
    $e = error_get_last();
    echo "shutdown: type ", $e['type'], ", line ", $e['line'], ", ", $e['message'], "\n";
    foreach ($e['trace'] ?? [] as $i => $f) {
        echo "  #$i ", isset($f['file']) ? basename($f['file']) . ':' . $f['line'] . ' ' : '[internal] ',
            ($f['class'] ?? '') . ($f['type'] ?? '') . $f['function'], "\n";
    }
});
var_dump(ini_get('fatal_error_backtraces'));

class Job
{
    public function run(array $items): void
    {
        array_map(fn ($x) => self::step($x), $items);
    }

    private static function step(int $x): void
    {
        if ($x === 2) {
            stop("item $x failed");
        }
        echo "item $x\n";
    }
}

function stop(string $why): void
{
    trigger_error($why, E_USER_ERROR);
}

echo "start\n";
(new Job())->run([1, 2, 3]);
echo "not reached\n";
