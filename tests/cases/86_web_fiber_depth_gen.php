<?php
// phpn-test: web-release-opt (the depths below are measured against -O3 frames)
// phpn-test: web-node-flags --stack-size=4000 --wasm-stack-switching-stack-size=4000
// phpn-test: ini fiber.stack_size=4M
// Generators and fibers at depth: a chain of `yield from` generators, generators iterated deep inside a fiber
// (and the fiber suspended from inside them), a recursive generator tree walked inside a fiber, deep recursion
// inside a generator body, and a stack that is used up: a catchable Error, as PHP throws when a fiber's
// fiber.stack_size is used up (PHP counts the C stack its internal calls use; phpn every call), after which the
// fiber goes on.

// a chain of 2500 generators, each delegating to the next with `yield from`
function chain(int $d, int $n): Generator
{
    if ($d === $n) {
        $got = yield "bottom $d";
        $got2 = yield "again $got";
        return $got2 * 2;
    }
    $r = yield from chain($d + 1, $n);
    return $r + 1;
}
$g = chain(0, 2500);
echo $g->current(), "\n";
echo $g->send(7), "\n";
$g->send(10);
echo "chain returned ", $g->getReturn(), "\n";

// the same chain inside a fiber, which suspends between the values
$f = new Fiber(function (): int {
    $g = chain(0, 600);
    $seen = [];
    foreach ($g as $v) {
        $seen[] = $v;
        $g->send(Fiber::suspend($v));
    }
    return count($seen) * 1000 + $g->getReturn();
});
$v = $f->start();
while (!$f->isTerminated()) {
    echo "fiber saw: $v\n";
    $v = $f->resume(3);
}
echo "fiber returned ", $f->getReturn(), "\n";

// 3000 calls deep in a fiber, a generator whose body suspends the fiber at every value
function gen_with_suspend(int $n): Generator
{
    for ($i = 0; $i < $n; $i++) {
        $back = Fiber::suspend("gen $i");
        yield $i => $back;
    }
}
function deep_iter(int $d): array
{
    if ($d > 0) return deep_iter($d - 1);
    $out = [];
    foreach (gen_with_suspend(4) as $k => $v) $out[] = "$k=$v";
    return $out;
}
$f = new Fiber(fn () => deep_iter(3000));
$msg = $f->start();
$n = 0;
while (!$f->isTerminated()) {
    echo "suspended in generator: $msg\n";
    gc_collect_cycles();
    $msg = $f->resume('v' . $n++);
}
echo implode(' ', $f->getReturn()), "\n";

// a binary tree walked with recursive `yield from`, inside a fiber that suspends at every 64th leaf
function tree(int $depth, string $path): Generator
{
    if ($depth === 0) {
        yield $path;
        return 1;
    }
    $l = yield from tree($depth - 1, $path . 'L');
    $r = yield from tree($depth - 1, $path . 'R');
    return $l + $r;
}
$walker = new Fiber(function (): int {
    $g = tree(10, '');
    $i = 0;
    foreach ($g as $leaf) {
        if ($i++ % 64 === 0) Fiber::suspend($leaf);
    }
    return $g->getReturn();
});
$leaves = [$walker->start()];
while (!$walker->isTerminated()) {
    $l = $walker->resume();
    if ($l !== null) $leaves[] = $l;
}
echo count($leaves), " stops, last ", end($leaves), ", ", $walker->getReturn(), " leaves\n";

// recursion inside a generator body (on the generator's own stack)
function count_down(int $n): int { return $n === 0 ? 0 : 1 + count_down($n - 1); }
function recursing_gen(): Generator
{
    foreach ([10, 300, 800] as $n) yield $n => count_down($n);
}
foreach (recursing_gen() as $n => $r) echo "generator recursion $n: $r\n";

// a stack used up by recursion through a callback: a catchable Error, in a fiber (made after a smaller
// fiber.stack_size is set) and in a generator
ini_set('fiber.stack_size', '256K');
function through_callbacks(int $n): int
{
    return array_map(fn ($x) => through_callbacks($n + 1) + $x, [1])[0];
}
function overflow_message(Throwable $e): string
{
    return get_class($e) . ': ' . substr($e->getMessage(), 0, 26);
}
$f = new Fiber(function (): string {
    try {
        through_callbacks(0);
    } catch (Error $e) {
        $first = overflow_message($e);
    }
    $back = Fiber::suspend($first);       // the fiber still works afterwards
    try {
        through_callbacks(0);
    } catch (Error $e) {
        return "$back, again " . overflow_message($e);
    }
    return 'no error';
});
echo $f->start(), "\n";
$f->resume('resumed');
echo $f->getReturn(), "\n";
function overflowing_gen(): Generator
{
    try {
        through_callbacks(0);
    } catch (Error $e) {
        yield overflow_message($e);
    }
    yield 'generator goes on';
}
foreach (overflowing_gen() as $line) echo $line, "\n";
