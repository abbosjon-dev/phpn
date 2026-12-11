<?php
// phpn-test: ini fiber.stack_size=64M
// phpn-test: web-only (native targets do not check the main stack)
// phpn-test: web-release-opt (the depths below are measured against -O3 frames)
// phpn-test: web-asyncify (with JSPI the main program runs on a secondary stack of the engine, which cannot be
// asked: there the overflow ends the program, as an uncaught Error)
// Recursion deeper than the JavaScript engine's stack allows throws a catchable Error ("Maximum call stack size
// ... reached") and the program goes on: on the main stack, in a fiber (whose 64 MB C stack outlasts the engine's
// stack), in a generator and in a fiber started deep in another one. PHP itself recurses on until its memory
// limit, so the output is compared with 86_web_stack_overflow.expected.

const DEEP = 150000;

function down(int $d): int
{
    return $d === 0 ? 0 : down($d - 1) + 1;
}

function down_finally(int $d, array &$log): int
{
    try {
        return $d === 0 ? 0 : down_finally($d - 1, $log) + 1;
    } finally {
        if ($d % 100 === 0) {
            $log[] = $d;
        }
    }
}

function what(Throwable $e): string
{
    return get_class($e) . (str_starts_with($e->getMessage(), 'Maximum call stack size') ? ': stack overflow' : ': ' . $e->getMessage());
}

// the main stack
try {
    echo down(DEEP), "\n";
} catch (Error $e) {
    echo 'main: ', what($e), "\n";
}
echo 'main again: ', down(1000), "\n";
$log = [];
try {
    down_finally(DEEP, $log);
} catch (Error $e) {
    echo 'main, finally: ', what($e), ', finally blocks run: ', count($log) > 10 ? 'yes' : 'no', "\n";
}
// caught many times over: the check (or the stack) is not left behind
$n = 0;
for ($i = 0; $i < 5; $i++) {
    try {
        down(DEEP);
    } catch (Error $e) {
        $n++;
    }
}
echo "caught $n times\n";

// a fiber
$f = new Fiber(fn () => down(DEEP));
try {
    $f->start();
} catch (Error $e) {
    echo 'fiber: ', what($e), ', terminated: ', $f->isTerminated() ? 'yes' : 'no', "\n";
}
// a fiber that catches it itself and suspends afterwards
$f = new Fiber(function () {
    try {
        down(DEEP);
    } catch (Error $e) {
        $got = Fiber::suspend('inside: ' . what($e));
        return $got + down(500);
    }
    return -1;
});
$v = $f->start();
echo 'fiber caught ', str_starts_with($v, 'inside: Error') ? 'it' : $v, "\n";
$f->resume(1);
echo 'fiber returned ', $f->getReturn(), "\n";

// a generator (its own 256 KB stack)
function gen(): Generator
{
    yield 1;
    yield down(DEEP);
}
try {
    foreach (gen() as $v) {
        echo "gen $v\n";
    }
} catch (Error $e) {
    echo 'generator: ', what($e), "\n";
}

// a fiber started 1000 calls deep in another fiber
function nest(int $d): string
{
    if ($d > 0) {
        return nest($d - 1);
    }
    $inner = new Fiber(fn () => down(DEEP));
    try {
        $inner->start();
        return 'no error';
    } catch (Error $e) {
        return 'inner: ' . what($e) . ', outer suspends: ' . Fiber::suspend('ok');
    }
}
$outer = new Fiber(fn () => nest(1000));
echo 'outer suspended: ', $outer->start(), "\n";
$outer->resume('yes');
echo $outer->getReturn(), "\n";
echo "done\n";
