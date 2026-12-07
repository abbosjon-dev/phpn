<?php
// Incremental GC: generators suspended (their stacks hold the only pointers to live objects) and resumed while a
// collection is in progress, closures capturing objects by value and by reference, static variables, and WeakMap /
// WeakReference tables changed during marking.
putenv('PHPN_GC=incremental');
putenv('PHPN_GC_THRESHOLD=262144');
putenv('PHPN_GC_STEP=4096');
putenv('PHPN_GC_PAUSE=0');
gc_collect_cycles();

final class Box
{
    public ?Box $next = null;

    public function __construct(public int $v, public string $s = '')
    {
    }
}

function churn(int $n): int
{
    $t = 0;
    for ($i = 0; $i < $n; $i++) {
        $a = ['x' => str_repeat('c', 20 + $i % 30), 'y' => [$i, $i + 1]];
        $t += count($a['y']);
    }
    return $t;
}

// generators: each keeps a chain of boxes only in its own locals
function chain(int $id, int $len): Generator
{
    $head = null;
    for ($i = 0; $i < $len; $i++) {
        $b = new Box($id * 1000 + $i, "g$id-$i");
        $b->next = $head;
        $head = $b;
        $got = yield $i => $b->v;
        if ($got !== null) {
            $head->s .= $got;
        }
    }
    $sum = 0;
    for ($x = $head; $x !== null; $x = $x->next) {
        $sum += $x->v + strlen($x->s);
    }
    return $sum;
}

function relay(int $id): Generator
{
    $inner = yield from chain($id, 50);
    yield -1 => $inner;
}

$gens = [];
for ($g = 0; $g < 20; $g++) {
    $gens[] = $g % 2 ? chain($g, 60) : relay($g);
}
$total = 0;
for ($step = 0; $step < 70; $step++) {
    foreach ($gens as $g => $gen) {
        if (!$gen->valid()) {
            continue;
        }
        $total += $gen->current();
        $gen->send($step % 5 === 0 ? "+$step" : null);
        churn(5);
    }
}
foreach ($gens as $g => $gen) {
    $total += $gen->getReturn() ?? 0;
}
echo "generators: $total\n";

// closures: captured objects and a captured reference updated while marking
$counter = 0;
$keep = [];
$makers = [];
for ($i = 0; $i < 300; $i++) {
    $box = new Box($i, str_repeat('b', $i % 40));
    $makers[] = function (int $k) use ($box, &$counter, &$keep) {
        $counter += $k;
        $nb = new Box($box->v + $k);
        $nb->next = $box;
        $keep[$box->v % 50] = $nb; // the old value becomes garbage
        return $nb;
    };
}
$acc = 0;
for ($r = 0; $r < 20; $r++) {
    foreach ($makers as $i => $f) {
        $acc += $f($r)->next->v;
    }
    churn(30);
}
$ks = 0;
foreach ($keep as $k => $b) {
    $ks += $k + $b->v + $b->next->v + strlen($b->next->s);
}
echo "closures: $counter $acc $ks\n";

// static variables holding growing data
function memo(int $n): int
{
    static $cache = [];
    if (!isset($cache[$n])) {
        $cache[$n] = new Box($n * 3, str_repeat('m', $n % 17));
    }
    return $cache[$n]->v + strlen($cache[$n]->s);
}
$m = 0;
for ($i = 0; $i < 4000; $i++) {
    $m += memo($i % 1500);
    churn(1);
}
echo "static: $m\n";

// WeakMap / WeakReference: entries added and removed during collections, values replaced
$objs = [];
$wm = new WeakMap();
$refs = [];
for ($i = 0; $i < 2000; $i++) {
    $o = new Box($i);
    $objs[] = $o;
    $wm[$o] = ['i' => $i, 'tag' => "w$i"];
    $refs[] = WeakReference::create($o);
    if ($i % 4 === 3) {
        $victim = $objs[$i - 2];
        unset($wm[$victim]);
    }
    if ($i % 10 === 0) {
        foreach ($wm as $k => $v) {
            if ($k->v === $i - 5) {
                $wm[$k] = ['i' => -$i, 'tag' => str_repeat('u', 10)];
            }
        }
    }
    churn(2);
}
$ws = 0;
foreach ($wm as $k => $v) {
    $ws += $k->v + $v['i'] + strlen($v['tag']);
}
$alive = 0;
foreach ($refs as $r) {
    $alive += $r->get() !== null ? 1 : 0;
}
echo "weak: ", count($wm), " $ws $alive\n";
