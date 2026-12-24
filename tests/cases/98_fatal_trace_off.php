<?php
// phpn-test: stderr
// fatal_error_backtraces off (ini_set): the location only, and no trace in error_get_last()
var_dump(ini_set('fatal_error_backtraces', '0'));
var_dump(ini_get('fatal_error_backtraces'));
register_shutdown_function(function () {
    $e = error_get_last();
    echo "shutdown: ", $e['message'], ", trace: ", var_export(isset($e['trace']), true), "\n";
});
function fail(): void
{
    trigger_error('without a trace', E_USER_ERROR);
}
fail();
