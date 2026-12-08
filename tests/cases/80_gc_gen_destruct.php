<?php
// phpn-test: no-web (wasm locals are scanned conservatively, so dropped cycles can stay reachable)
// Generational GC and __destruct. phpn calls a destructor when the collector finds the object unreachable (the next
// statement after a collection) or at exit, not when the last reference goes away as PHP does, so this test only
// looks at the destructor log at points where both agree: after gc_collect_cycles(), which is always a full
// collection. In between, minor collections run all the time (tiny nursery): they must find young garbage with a
// destructor, must not run the destructor of a young object that only an old object (or a generator, a closure, a
// static variable) still references, and old garbage waits for a major collection. Objects dropped together are
// dropped in creation order, the order in which phpn runs the destructors of one batch.
// Each phase runs in a function, so that no stale stack slot of the phase keeps an object alive (the collector scans
// the stack conservatively), and an object with a destructor never references another one (phpn runs the second
// destructor one collection later).
putenv('PHPN_GC=generational');
putenv('PHPN_GC_NURSERY=65536');
putenv('PHPN_GC_THRESHOLD=1048576');
putenv('PHPN_GC_ADAPT=0');
gc_collect_cycles();

final class Res
{
    /** @var int[] */
    public static array $log = [];
    public array $data = [];

    public function __construct(public int $id)
    {
        $this->data = [str_repeat('d', 16 + $id % 32), $id];
    }

    public function __destruct()
    {
        self::$log[] = $this->id;
    }
}

final class Box
{
    public ?Res $res = null;
    public ?Box $next = null;
    public array $more = [];

    public function __construct(public int $id)
    {
    }
}

function churn(int $n): int
{
    $t = 0;
    for ($i = 0; $i < $n; $i++) {
        $a = ['k' => str_repeat('c', 10 + $i % 20), 'v' => [$i], 'b' => new Box($i)];
        $t += strlen($a['k']) + $a['b']->id;
    }
    return $t;
}

// overwrites the stack below the caller (where the phase just ran) before a checkpoint
function scrub(int $d): int
{
    $a = [$d, $d + 1, $d + 2];
    return $d ? scrub($d - 1) + count($a) : 0;
}

function full(): void
{
    gc_disable(); // no collection while the stack still holds stale pointers
    scrub(300);
    gc_enable();
    gc_collect_cycles();
}

function report(string $what): void
{
    $log = Res::$log;
    sort($log);
    $sum = 0;
    foreach ($log as $id) {
        $sum = ($sum * 31 + $id) % 1000000007;
    }
    echo "$what: ", count($log), " destroyed, sum $sum", count($log) ? ', first ' . $log[0] . ', last ' . $log[count($log) - 1] : '', "\n";
    Res::$log = [];
}

// 1. young garbage with destructors: found by minor collections (or by the full one below)
function youngGarbage(): void
{
    for ($i = 0; $i < 2000; $i++) {
        $b = new Box($i);
        $b->res = new Res($i);
        $b->more[] = new Res(100000 + $i);
        churn(10);
    }
}
youngGarbage();
full();
report('young garbage');

// 2. young objects held only by old ones must survive every minor collection
function replacePeers(array $holders): void
{
    for ($i = 0; $i < 3000; $i++) {
        $h = $holders[$i % 300];
        $h->res = new Res(300000 + $i);   // the previous one becomes garbage
        $h->more[$i % 4] = new Res(400000 + $i);
        churn(8);
    }
}
function countAlive(array $holders): int
{
    $alive = 0;
    foreach ($holders as $h) {
        $alive += $h->res->id > 0 ? 1 : 0;
        foreach ($h->more as $d) {
            $alive += $d instanceof Res ? 1 : 0;
        }
    }
    return $alive;
}
$holders = [];
for ($i = 0; $i < 300; $i++) {
    $holders[] = new Box(200000 + $i);
}
full(); // the holders are old
replacePeers($holders);
full();
report('replaced');
echo "still referenced: ", countAlive($holders), "\n";

// 3. young objects held only by a suspended generator, a closure and a static variable
function holder(): Generator
{
    $mine = [];
    while (($x = yield count($mine)) !== null) {
        $mine[] = $x;
    }
    return array_sum(array_map(fn (Res $r) => $r->id, $mine));
}
function keep(?Res $r): int
{
    static $kept = [];
    if ($r !== null) {
        $kept[] = $r;
    }
    return count($kept);
}
function feed(Generator $gen, Closure $put): void
{
    for ($i = 0; $i < 600; $i++) {
        $gen->send(new Res(500000 + $i));
        $put(new Res(600000 + $i));
        keep(new Res(700000 + $i));
        churn(20);
    }
}
$gen = holder();
$gen->current();
$bag = [];
$put = function (Res $r) use (&$bag): void { $bag[] = $r; };
full();
feed($gen, $put);
full();
report('held by a generator, a closure, a static');
$gen->send(null);
echo "generator: ", $gen->getReturn(), " closure: ", count($bag), " static: ", keep(null), "\n";

// 4. old garbage: promoted, then dropped; only a major collection finds it
function dropOld(array &$olds): void
{
    for ($i = 0; $i < 500; $i++) {
        $olds[$i] = null; // creation order
    }
    churn(5000); // minor collections only: the old objects are not theirs to find
}
function makeOld(): array
{
    $olds = [];
    for ($i = 0; $i < 500; $i++) {
        $olds[] = new Res(800000 + $i);
    }
    return $olds;
}
$olds = makeOld();
full();
dropOld($olds);
full();
report('old garbage');

// 5. one batch, dropped in creation order with the collector off, then collected at once: creation order
function batch(): void
{
    $batch = [];
    for ($i = 0; $i < 20; $i++) {
        $batch[] = new Res(900000 + $i);
    }
    for ($i = 0; $i < 20; $i++) {
        $batch[$i] = null;
    }
}
gc_disable();
batch();
gc_enable();
full();
echo "batch order: ", implode(',', array_map(fn ($id) => $id - 900000, Res::$log)), "\n";
Res::$log = [];

// 6. cycles between old and young boxes, each holding a resource
function linkRing(array $ring): void
{
    foreach ($ring as $i => $old) {
        $y = new Box(1100000 + $i);
        $y->res = new Res(1100000 + $i);
        $y->next = $old;
        $old->next = $y; // old <-> young
        churn(10);
    }
}
function makeRing(): array
{
    $ring = [];
    for ($i = 0; $i < 200; $i++) {
        $ring[$i] = new Box(1000000 + $i);
        $ring[$i]->res = new Res(1000000 + $i);
    }
    return $ring;
}
function ringPhase(): void
{
    $ring = makeRing();
    full(); // the ring is old
    linkRing($ring);
}
ringPhase();
full();
report('old-young cycles');
