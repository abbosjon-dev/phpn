<?php
// phpn-test: web-release-opt (the depths below are measured against -O3 frames)
// Many fibers suspended at the same time, each at its own depth (on the web target with ASYNCIFY each one keeps
// the wasm locals of its suspended calls in a buffer of their size), resumed in turns while garbage is collected;
// fibers that finish or are dropped while suspended give their stacks back, so thousands can be made one after
// another.

function climb(int $id, int $d, int $max, array &$log): int
{
    $here = ['id' => $id, 'd' => $d];
    if ($d === $max) {
        $total = 0;
        for ($round = 0; $round < 3; $round++) {
            $total += Fiber::suspend("$id:$round");
        }
        $log[] = $here['id'];
        return $total;
    }
    return climb($id, $d + 1, $max, $log) + ($here['d'] === $d ? 1 : 0);
}

$log = [];
$fibers = [];
$n = 200;
for ($i = 0; $i < $n; $i++) {
    $fibers[$i] = new Fiber(function (int $id) use ($i, &$log): int { return climb($id, 0, 50 + ($i * 37) % 450, $log); });
}
$firsts = [];
foreach ($fibers as $i => $f) {
    $firsts[] = $f->start($i);
}
echo count($firsts), " suspended, first ", $firsts[0], ", last ", end($firsts), "\n";
for ($round = 0; $round < 3; $round++) {
    $garbage = [];
    foreach ($fibers as $i => $f) {
        $garbage[] = array_fill(0, 20, "r$round-$i");   // allocations between the switches
        $f->resume($round + 1);
    }
    gc_collect_cycles();
}
$sum = 0;
foreach ($fibers as $i => $f) {
    $sum += $f->getReturn();
}
echo "all terminated: ", count(array_filter($fibers, fn ($f) => $f->isTerminated())), ", sum $sum\n";
echo "finish order: ", implode(',', array_slice($log, 0, 10)), " ... ", count($log), " fibers\n";

// short-lived fibers one after another: each one's stack is released when it finishes
$total = 0;
for ($i = 0; $i < 3000; $i++) {
    $f = new Fiber(function (int $k): int {
        $v = Fiber::suspend($k);
        return $v * 2;
    });
    $total += $f->start($i);
    $f->resume($i);
    $total += $f->getReturn();
}
echo "short-lived: $total\n";

// fibers dropped while suspended (never resumed): collected, their stacks released
$kept = 0;
for ($i = 0; $i < 2000; $i++) {
    $f = new Fiber(function () use ($i): void {
        $payload = str_repeat('p', 100) . $i;
        Fiber::suspend(strlen($payload));
        echo "never\n";
    });
    $kept += $f->start();
    unset($f);
    if ($i % 500 === 0) gc_collect_cycles();
}
echo "dropped while suspended: $kept\n";

// fibers that start fibers: a chain 100 fibers long, each suspended inside the next one's start()
function chain(int $k): int
{
    if ($k === 0) {
        return Fiber::suspend('bottom');
    }
    $inner = new Fiber(fn () => chain($k - 1));
    $v = $inner->start();
    while (!$inner->isTerminated()) {
        $v = $inner->resume(Fiber::suspend($v));
    }
    return $inner->getReturn() + 1;
}
$top = new Fiber(fn () => chain(100));
echo $top->start(), "\n";
$top->resume(1000);
echo "chain: ", $top->getReturn(), "\n";
