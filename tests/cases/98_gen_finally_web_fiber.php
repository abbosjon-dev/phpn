<?php
// the finally blocks of a fiber suspended at the end of the script run at shutdown (a single one, so that every
// build agrees with PHP, the web's ASYNCIFY ones too)

$f = new Fiber(function (string $name) {
    try {
        try {
            echo "$name: started\n";
            $v = Fiber::suspend('first');
            echo "$name: resumed with $v\n";
            Fiber::suspend('second');
        } finally {
            echo "$name: inner finally\n";
        }
    } catch (Throwable $e) {
        echo "$name: not caught\n";
    } finally {
        echo "$name: outer finally\n";
    }
});
echo $f->start('fiber'), "\n";
echo $f->resume('x'), "\n";
echo "end of script\n";
