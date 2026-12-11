<?php
// phpn-test: ini fiber.stack_size=16M
// phpn-test: web-release-opt (the depths below are measured against -O3 frames)
// phpn-test: web-node-flags --stack-size=4000 --wasm-stack-switching-stack-size=4000
// phpn-test: skip-mode PHPN_GC_STRESS (12000 frames with an array each: GC stress collects at every 5th allocation)
// (node's default engine stack, as a browser's, holds about 8000 such PHP calls; with JSPI a fiber runs on a stack
// of its own, sized by the second flag)
// Deep recursion inside fibers: suspended 12000 PHP calls deep (on the web target with ASYNCIFY every wasm frame of
// the fiber is unwound into a buffer at each switch), values passed down and up through every frame, suspended at
// many depths on the way down and up, exceptions thrown from the deepest frame through finally blocks, and
// garbage collections while the deep stack is suspended and while it runs.

const DEPTH = 12000;

function down(int $d, array $path): int
{
    $s = "level-$d";                       // a string and an array live in every frame
    $path[] = $d;
    if ($d === DEPTH) {
        $got = Fiber::suspend(['depth' => $d, 'path' => count($path)]);
        return $got + strlen($s) - strlen("level-$d");
    }
    $r = down($d + 1, $d % 1000 === 0 ? [$d] : $path);
    return $r + 1 + ($s === "level-$d" ? 0 : 1000000);
}

$f = new Fiber(fn (int $start) => down($start, []));
$info = $f->start(0);
echo "suspended at depth ", $info['depth'], " with ", $info['path'], " entries\n";
// garbage made while the deep fiber sits suspended: its frames' arrays and strings must survive
$junk = [];
for ($i = 0; $i < 20000; $i++) {
    $junk[] = str_repeat('x', $i % 50) . $i;
    if (count($junk) > 500) $junk = [];
}
gc_collect_cycles();
$f->resume(5);
echo "returned ", $f->getReturn(), "\n";

// suspend on the way down and on the way up, every 1500 calls: a switch at each of those depths
function walk(int $d, int $max): int
{
    $local = [$d, (string)$d];
    if ($d % 1500 === 0) {
        $back = Fiber::suspend("down $d");
        if ($back !== $d) return -1;
    }
    $sum = $d < $max ? walk($d + 1, $max) : 0;
    if ($d % 1500 === 0) {
        Fiber::suspend("up $d");
    }
    return $sum + ($local[0] === (int)$local[1] ? 1 : 0);
}
$w = new Fiber(fn () => walk(0, DEPTH));
$msg = $w->start();
$seen = [];
while (!$w->isTerminated()) {
    $seen[] = $msg;
    [$dir, $n] = explode(' ', $msg);
    $msg = $w->resume($dir === 'down' ? (int)$n : null);
}
echo implode(', ', $seen), "\n";
echo "walk returned ", $w->getReturn(), "\n";

// an exception thrown at the deepest frame unwinds every frame (finally blocks run) and leaves the fiber
$finallies = 0;
function thrower(int $d): int
{
    global $finallies;
    try {
        if ($d === DEPTH) {
            Fiber::suspend('deep');
            throw new RuntimeException("thrown at $d");
        }
        return thrower($d + 1);
    } finally {
        $finallies++;
    }
}
$t = new Fiber(fn () => thrower(0));
echo $t->start(), "\n";
try {
    $t->resume();
} catch (RuntimeException $e) {
    echo "caught: ", $e->getMessage(), ", finally blocks run: $finallies\n";
}

// throw() into a fiber suspended deep down: caught there, the fiber goes on
function catcher(int $d): string
{
    if ($d === DEPTH) {
        try {
            Fiber::suspend('waiting');
        } catch (LogicException $e) {
            return "caught at $d: " . $e->getMessage();
        }
        return 'not thrown';
    }
    return catcher($d + 1);
}
$c = new Fiber(fn () => catcher(0));
$c->start();
$c->throw(new LogicException('from outside'));
echo $c->getReturn(), "\n";

// two deep fibers suspended at the same time, resumed alternately
$a = new Fiber(function (): int {
    $n = 0;
    for ($i = 0; $i < 3; $i++) $n += down(DEPTH - 6000, []);
    return $n;
});
$b = new Fiber(function (): int { return down(DEPTH - 9000, []); });
$x = $a->start();
$y = $b->start();
echo "a at {$x['depth']}, b at {$y['depth']}\n";
$a->resume(1);
$b->resume(2);
$a->resume(3);
$a->resume(4);
echo "a: ", $a->getReturn(), ", b: ", $b->getReturn(), "\n";

// deep recursion that never suspends, inside a fiber started from deep main-stack code
function plain(int $d): int { return $d === 0 ? 0 : 1 + plain($d - 1); }
function nest(int $d): int
{
    if ($d > 0) return nest($d - 1);
    $f = new Fiber(fn () => plain(DEPTH));
    $f->start();
    return $f->getReturn();
}
echo "plain: ", nest(2000), "\n";
