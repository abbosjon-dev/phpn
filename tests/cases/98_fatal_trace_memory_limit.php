<?php
// the memory limit error, as PHP 8.6 reports it: the output buffers are discarded, error_get_last() has no trace
// (the message is checked in the shutdown function: the sizes PHP's allocator reports are its own)
register_shutdown_function(function () {
    $e = error_get_last();
    echo "shutdown: type ", $e['type'], ", line ", $e['line'], ", ",
        str_starts_with($e['message'], 'Allowed memory size of 16777216 bytes exhausted (tried to allocate ') ? 'memory limit' : $e['message'],
        ", trace: ", var_export(isset($e['trace']), true), "\n";
    echo "ob level ", ob_get_level(), "\n";
});
function grow(array $parts): void
{
    while (true) {
        $parts[] = str_repeat('y', 100000);
    }
}
class Runner
{
    public function go(): void
    {
        grow([]);
    }
}
ini_set('memory_limit', '16M');
echo "start\n";
ob_start();
echo "this is discarded\n";
(new Runner())->go();
