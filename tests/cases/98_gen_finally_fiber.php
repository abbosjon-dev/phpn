<?php
// phpn-test: web-jspi-only (ASYNCIFY: dead wasm locals keep a dropped generator; its finally blocks run later)
// a fiber dropped while suspended is unwound: its finally blocks run, its catch blocks do not, and
// Fiber::suspend() in a finally block then throws FiberError; at the end of the script unfinished fibers are
// unwound too

function work(string $name): void {
    try {
        try {
            echo "$name: suspend\n";
            Fiber::suspend();
            echo "$name: resumed (not reached)\n";
        } catch (Throwable $e) {
            echo "$name: catch (not run)\n";
        } finally {
            echo "$name: inner finally\n";
        }
    } finally {
        echo "$name: outer finally\n";
    }
}

$f = new Fiber(function () { work('unset'); });
$f->start();
unset($f);
echo "after unset\n";

function local(): void {
    $f = new Fiber(function () { work('local'); });
    $f->start();
    echo "local returns\n";
}
local();
echo "after local\n";

// a suspend in the finally block of a force-closed fiber throws (and can be caught there)
$f = new Fiber(function (): void {
    try {
        Fiber::suspend(1);
    } finally {
        try {
            Fiber::suspend(2);
        } catch (FiberError $e) {
            echo "FiberError: ", $e->getMessage(), "\n";
        }
    }
});
$f->start();
$f = null;

// an exception from the finally block comes out where the fiber was dropped
$f = new Fiber(function (): void {
    try {
        Fiber::suspend();
    } finally {
        throw new Exception('from fiber finally');
    }
});
$f->start();
try {
    unset($f);
    echo "next\n";
} catch (Exception $e) {
    echo "caught: ", $e->getMessage(), "\n";
}

// a generator suspended inside a fiber's suspended stack: both unwind
function counter() {
    try {
        for ($i = 0; ; $i++) {
            Fiber::suspend($i);
            yield $i;
        }
    } finally {
        echo "counter: finally\n";
    }
}
$f = new Fiber(function (): void {
    try {
        foreach (counter() as $v) {
            echo "counter gave $v\n";
        }
    } finally {
        echo "fiber with counter: finally\n";
    }
});
echo "suspended with ", $f->start(), "\n";
echo "suspended with ", $f->resume(), "\n";

// left suspended: unwound at the end of the script, the last global first
$a = new Fiber(function () { work('shutdown a'); });
$a->start();
$b = new Fiber(function () { work('shutdown b'); });
$b->start();
echo "end of script\n";
