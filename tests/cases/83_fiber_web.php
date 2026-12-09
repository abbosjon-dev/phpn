<?php
// Fiber on every target (native: runtime/gen.c's own stacks; web: emscripten fibers with ASYNCIFY, or JSPI): nested
// fibers, exceptions across suspend, fibers inside generators and generators inside fibers, and a GC while fibers sit
// suspended with live data only on their stacks (run it under PHPN_GC_STRESS=5 too).

function show(string $label, mixed $v): void { echo $label, ': ', var_export($v, true), "\n"; }

// basic round trip: values in both directions, getReturn, status
$f = new Fiber(function (string $greet, int $n): string {
    $got = Fiber::suspend("$greet-1");
    show('fiber got', $got);
    for ($i = 0; $i < $n; $i++) {
        $got = Fiber::suspend($i * 10);
        show('loop got', $got);
    }
    return "done:$greet";
});
show('started', $f->isStarted());
show('first', $f->start('hi', 3));
show('suspended', $f->isSuspended());
$v = $f->resume('A');
while (!$f->isTerminated()) {
    show('out', $v);
    $v = $f->resume("r$v");
}
show('return', $f->getReturn());
show('terminated', $f->isTerminated());

// nested fibers: the inner suspends to the outer, the outer to the main code
$outer = new Fiber(function (): int {
    $inner = new Fiber(function (): int {
        echo "inner start\n";
        $x = Fiber::suspend('inner-1');
        echo "inner resumed with $x\n";
        $y = Fiber::suspend('inner-2');
        echo "inner resumed with $y\n";
        return $x + $y;
    });
    $a = $inner->start();
    echo "outer saw $a\n";
    $fromMain = Fiber::suspend('outer-1');
    echo "outer resumed with $fromMain\n";
    $b = $inner->resume(5);
    echo "outer saw $b\n";
    show('current is outer', Fiber::getCurrent() !== null && Fiber::getCurrent() !== $inner);
    $inner->resume(7);
    return $inner->getReturn() * 2;
});
show('main got', $outer->start());
show('main got', $outer->resume(42));
show('outer return', $outer->getReturn());
show('no current in main', Fiber::getCurrent());

// exceptions: thrown into a fiber at its suspend, caught there; thrown out of a fiber to the resume() caller
$f = new Fiber(function (): string {
    try {
        Fiber::suspend('waiting');
    } catch (RuntimeException $e) {
        echo "caught in fiber: ", $e->getMessage(), "\n";
    }
    $v = Fiber::suspend('again');
    throw new LogicException("boom after $v");
});
show('s', $f->start());
show('s', $f->throw(new RuntimeException('injected')));
try {
    $f->resume('x');
} catch (LogicException $e) {
    echo "caught in main: ", $e->getMessage(), "\n";
}
try {
    $f->getReturn();
} catch (FiberError $e) {
    echo "FiberError: ", $e->getMessage(), "\n";
}
// an exception unwinding through frames inside the fiber, with finally blocks
function deep(int $n): void {
    try {
        if ($n === 0) {
            Fiber::suspend('bottom');
            throw new DomainException('from the bottom');
        }
        deep($n - 1);
    } finally {
        echo "finally $n\n";
    }
}
$f = new Fiber(fn () => deep(3));
show('deep', $f->start());
try {
    $f->resume();
} catch (DomainException $e) {
    echo "caught: ", $e->getMessage(), "\n";
}
// errors
foreach ([
    fn () => Fiber::suspend(1),
    function () { $f = new Fiber(fn () => 1); $f->start(); $f->start(); },
    function () { $f = new Fiber(fn () => 1); $f->resume(); },
    function () { $f = new Fiber(fn () => Fiber::suspend()); $f->start(); $f->getReturn(); },
] as $bad) {
    try {
        $bad();
    } catch (FiberError $e) {
        echo get_class($e), ': ', $e->getMessage(), "\n";
    }
}

// a generator inside a fiber: the fiber suspends from within the generator body
function gen(): Generator {
    for ($i = 1; $i <= 3; $i++) {
        $s = Fiber::suspend("gen-$i");
        yield $i => $s;
    }
    return 'gen-ret';
}
$f = new Fiber(function (): string {
    $g = gen();
    $out = [];
    foreach ($g as $k => $v) $out[] = "$k=$v";
    return implode(',', $out) . ' ' . $g->getReturn();
});
$v = $f->start();
$n = 0;
while (!$f->isTerminated()) {
    echo "suspended at $v\n";
    $v = $f->resume('s' . ++$n);
}
show('gen in fiber', $f->getReturn());

// fibers inside a generator: each value the generator yields comes from a fiber it drives
function fromFibers(int $n): Generator {
    $fibers = [];
    for ($i = 0; $i < $n; $i++) {
        $fibers[] = new Fiber(function () use ($i): string {
            $acc = "f$i";
            for ($j = 0; $j < 2; $j++) $acc .= ':' . Fiber::suspend($acc);
            return $acc;
        });
    }
    foreach ($fibers as $i => $fb) yield $fb->start();
    for ($round = 0; $round < 2; $round++) {
        foreach ($fibers as $i => $fb) yield $fb->resume("r$round");
    }
    foreach ($fibers as $fb) yield $fb->getReturn();
}
echo implode(' ', iterator_to_array(fromFibers(3), false)), "\n";

final class Box { public function __construct(public int $id, public array $items) {} }

// GC: data reachable only from the stacks of suspended fibers survives collections
$fibers = [];
for ($i = 0; $i < 20; $i++) {
    $fibers[] = new Fiber(function () use ($i): int {
        $local = [];
        for ($k = 0; $k < 50; $k++) $local[] = str_repeat(chr(65 + $i % 26), $k % 7 + 1) . $k;
        $obj = new Box($i, $local);
        $sum = 0;
        for ($round = 0; $round < 3; $round++) {
            $more = Fiber::suspend($round);
            $obj->items[] = $more;
            $sum += count($obj->items);
        }
        return $sum + strlen(implode('', $obj->items));
    });
}
foreach ($fibers as $fb) $fb->start();
for ($round = 0; $round < 3; $round++) {
    $junk = [];
    for ($k = 0; $k < 2000; $k++) $junk[] = ['x' => str_repeat('j', 20), 'k' => $k];
    unset($junk);
    gc_collect_cycles();
    foreach ($fibers as $i => $fb) $fb->resume("m$round-$i");
}
$total = 0;
foreach ($fibers as $fb) $total += $fb->getReturn();
show('gc total', $total);

// abandoned suspended fibers become garbage
for ($i = 0; $i < 60; $i++) {
    $f = new Fiber(function () use ($i): void { $s = str_repeat('z', 100 + $i); Fiber::suspend($s); echo "never\n"; });
    $f->start();
}
unset($f);
gc_collect_cycles();
echo "end\n";
