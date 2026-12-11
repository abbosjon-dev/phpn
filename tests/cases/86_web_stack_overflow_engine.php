<?php
// phpn-test: ini fiber.stack_size=64M
// phpn-test: web-only (the JavaScript engine's stack)
// phpn-test: web-release-opt (the depths below are measured against -O3 frames)
// phpn-test: web-env PHPN_WEB_STACK_PROBE=0
// The JavaScript engine's stack used up without the check that throws the Error before it is (as deep recursion in
// a builtin would): the engine's RangeError unwinds the fiber's wasm frames, and the fiber ends with the stack
// overflow Error in the code that resumed it (with ASYNCIFY the fiber trampoline catches the RangeError, with JSPI
// the fiber's own JSPI call), whose frames are intact; fibers and collections go on working afterwards.

const DEEP = 150000;

function down(int $d): int
{
    return $d === 0 ? 0 : down($d - 1) + 1;
}

function what(Throwable $e): string
{
    return get_class($e) . (str_starts_with($e->getMessage(), 'Maximum call stack size') ? ': stack overflow' : ': ' . $e->getMessage());
}

function suspendAt(int $d): int
{
    return $d === 0 ? Fiber::suspend($d) : suspendAt($d - 1) + 1;
}

$f = new Fiber(fn () => down(DEEP));
try {
    $f->start();
    echo "no error\n";
} catch (Error $e) {
    echo 'fiber: ', what($e), ', terminated: ', $f->isTerminated() ? 'yes' : 'no', "\n";
}

// it overflows after it was suspended and resumed (rewound, with ASYNCIFY)
$f = new Fiber(function () {
    $x = Fiber::suspend(1);
    return down($x);
});
$f->start();
try {
    $f->resume(DEEP);
} catch (Error $e) {
    echo 'resumed fiber: ', what($e), "\n";
}

// started 1000 calls deep in another fiber, which catches it and suspends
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
gc_collect_cycles();
$outer->resume('yes');
echo $outer->getReturn(), "\n";

// fibers still switch, at depth, with collections
$fs = [];
for ($i = 0; $i < 20; $i++) {
    $fs[$i] = new Fiber(fn () => suspendAt(100 * $i));
    $fs[$i]->start();
}
gc_collect_cycles();
$sum = 0;
foreach ($fs as $i => $fb) {
    $fb->resume(0);
    $sum += $fb->getReturn();
}
echo "sum $sum\n";
$data = [];
for ($i = 0; $i < 20000; $i++) {
    $data[] = ['i' => $i, 's' => str_repeat('x', $i % 50)];
}
echo count($data), "\n";
echo "done\n";
