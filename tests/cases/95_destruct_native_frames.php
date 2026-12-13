<?php
// __destruct timing inside functions (the frame of a function is exact on every target: the stale copies the C
// compiler leaves in it must not delay a destructor, the registers it saved for its caller must keep the caller's
// objects): nested functions, recursion, loops, try/finally, cycles collected at every depth

class T
{
    public $peer = null;
    public function __construct(public string $n) { echo "  open {$this->n}\n"; }
    public function __destruct() { echo "  close {$this->n}\n"; }
}

class Holder
{
    public $peer = null;
}

function share(T $t): T { $u = $t; return $u; }

// a shared object (not an owning variable) dropped in a nested function, while every caller holds its own
function level3(T $held): void
{
    $a = new T('l3');
    $b = share($a);
    $a = null;
    echo "  l3: one left\n";
    $b = null;
    echo "  l3: dropped, still holding {$held->n}\n";
}
function level2(T $held): void
{
    $mine = new T('l2');
    level3($mine);
    echo "  l2 back, {$held->n} {$mine->n}\n";
}
function level1(): void
{
    $mine = new T('l1');
    level2($mine);
    echo "  l1 back\n";
}
echo "nested\n";
level1();
echo "after nested\n";

// a cycle made and collected at each depth of a recursion; the levels above keep theirs
function cyc(int $d): int
{
    $keep = new T("keep$d");
    $a = new T("cyc$d");
    $b = new Holder();
    $a->peer = $b;
    $b->peer = $a;
    $a = $b = null;
    $n = gc_collect_cycles();
    echo "  depth $d freed $n, keeps {$keep->n}\n";
    $inner = $d > 0 ? cyc($d - 1) : 0;
    echo "  depth $d back\n";
    return $n + $inner;
}
echo "recursion\n";
echo "total ", cyc(3), "\n";
echo "after recursion\n";

// loops: shared objects replaced at every iteration, inside a function called from a loop
function loop(string $tag, int $n): void
{
    $prev = null;
    for ($i = 0; $i < $n; $i++) {
        $o = new T("$tag$i");
        $copy = share($o);
        $prev = $copy;
        $o = $copy = null;
        echo "  $tag iteration $i\n";
    }
    echo "  $tag loop done\n";
}
echo "loops\n";
for ($j = 0; $j < 2; $j++) {
    loop("x$j-", 3);
    echo "  outer $j\n";
}
echo "after loops\n";

// a cycle in a loop of a function, collected each time
function cycles_loop(int $n): int
{
    $sum = 0;
    foreach (range(1, $n) as $i) {
        $a = new T("r$i");
        $a->peer = $a;
        $a = null;
        $sum += gc_collect_cycles();
        echo "  collected r$i\n";
    }
    return $sum;
}
echo "cycles in a loop: ", cycles_loop(3), "\n";

// try/finally: a drop in the try, in the finally, and an exception that unwinds through a function
function guarded(bool $throw): string
{
    $g = new T($throw ? 'g-throw' : 'g-ok');
    try {
        $t = share(new T('in-try'));
        $t = null;
        echo "  try body\n";
        if ($throw) {
            throw new RuntimeException('boom');
        }
        return 'returned';
    } finally {
        $f = share(new T('in-finally'));
        $f = null;
        echo "  finally, still {$g->n}\n";
    }
}
echo "try/finally\n";
echo "  ", guarded(false), "\n";
try {
    guarded(true);
} catch (RuntimeException $e) {
    echo "  caught {$e->getMessage()}\n";
}
echo "after try/finally\n";

// an exception thrown deep down: every level's locals go on the way up, in order
function deep(int $d): void
{
    $o = share(new T("deep$d"));
    if ($d === 0) {
        throw new LogicException('bottom');
    }
    deep($d - 1);
}
try {
    deep(2);
} catch (LogicException $e) {
    echo "caught {$e->getMessage()}\n";
}

// a closure and a method: their frames are functions too
class Box
{
    public function run(): void
    {
        $x = share(new T('method'));
        $x = null;
        echo "  method dropped\n";
        $fn = function () {
            $y = share(new T('closure'));
            $y = null;
            echo "  closure dropped\n";
        };
        $fn();
        echo "  method end\n";
    }
}
(new Box)->run();
echo "end\n";
