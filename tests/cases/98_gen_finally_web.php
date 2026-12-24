<?php
// the finally blocks of a generator suspended at the end of the script run at shutdown, after the shutdown
// functions (a single one, so that every build agrees with PHP, the web's ASYNCIFY ones too)

function lines() {
    try {
        try {
            yield 'first';
            yield 'second';
        } finally {
            echo "generator: inner finally\n";
        }
    } catch (Throwable $e) {
        echo "generator: not caught\n";
    } finally {
        echo "generator: outer finally\n";
    }
}

$g = lines();
echo $g->current(), "\n";
$g->next();
echo $g->current(), "\n";
register_shutdown_function(function () {
    echo "shutdown function\n";
});
echo "end of script\n";
