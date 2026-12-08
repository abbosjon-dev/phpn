<?php
// Generational GC with incremental major collections (PHPN_GC=generational+incremental): old closures whose captured
// variables (by value and by reference) get young values, suspended generators (promoted while suspended) that are
// sent young objects and keep them only on their own stacks, and old SplObjectStorage / WeakMap / WeakReference /
// ArrayObject containers that take young keys and values -- all while minor collections run every few hundred
// allocations and major collections are marked in small steps. Real PHP ignores the variables.
putenv('PHPN_GC=generational+incremental');
putenv('PHPN_GC_NURSERY=65536');
putenv('PHPN_GC_THRESHOLD=524288');
putenv('PHPN_GC_STEP=4096');
putenv('PHPN_GC_PAUSE=0');
putenv('PHPN_GC_ADAPT=0');
gc_collect_cycles();

final class Item
{
    public ?Item $next = null;

    public function __construct(public int $v, public string $s = '')
    {
    }
}

$seed = 5;
function rnd(int $n): int
{
    global $seed;
    $seed = ($seed * 1103515245 + 12345) & 0x7fffffff;
    return ($seed >> 8) % $n;
}

function churn(int $n): int
{
    $t = 0;
    for ($i = 0; $i < $n; $i++) {
        $a = [str_repeat('x', 8 + $i % 24), [$i, $i + 1], new Item($i)];
        $t += strlen($a[0]) + $a[2]->v;
    }
    return $t;
}

// 1. closures: 300 accumulators, each with a by-reference cell and an object captured by value; promoted, then fed
$accs = [];
for ($i = 0; $i < 300; $i++) {
    $list = [];
    $box = new Item($i, "box-$i");
    $accs[] = [
        function (Item $it) use (&$list, $box): int {
            $list[] = $it;           // the old reference cell's array grows with young items
            if (count($list) > 6) {
                array_shift($list);
            }
            $box->next = $it;        // an old object captured by value points to a young one
            return count($list);
        },
        function () use (&$list, $box): int {
            $t = $box->v;
            foreach ($list as $it) {
                $t += $it->v + strlen($it->s);
            }
            return $t + ($box->next?->v ?? 0);
        },
    ];
}
gc_collect_cycles();
for ($i = 0; $i < 6000; $i++) {
    [$add] = $accs[rnd(300)];
    $add(new Item($i, str_repeat('i', 1 + $i % 9)));
    churn(3);
}
$t = 0;
foreach ($accs as [, $total]) {
    $t = ($t * 31 + $total()) % 1000000007;
}
echo "closures: $t\n";

// 2. a closure created now (young) that captures young values, stored into an old array
$handlers = array_fill(0, 50, null);
gc_collect_cycles();
for ($i = 0; $i < 3000; $i++) {
    $payload = ['id' => $i, 'tag' => "h$i", 'item' => new Item($i * 3)];
    $handlers[rnd(50)] = fn (int $k) => $payload['item']->v + $k + strlen($payload['tag']);
    churn(4);
}
$t = 0;
foreach ($handlers as $k => $h) {
    $t += $h === null ? 0 : $h($k);
}
echo "arrow functions: $t\n";

// 3. generators: suspended, promoted while suspended, then sent young items that only their stacks hold
function collector(int $id): Generator
{
    $keep = [];
    $last = null;
    while (true) {
        $got = yield count($keep);
        if ($got === null) {
            break;
        }
        $got->next = $last;  // a chain on the generator's stack
        $last = $got;
        $keep[$got->v % 5] = $got;
    }
    $t = $id;
    for ($x = $last; $x !== null; $x = $x->next) {
        $t = ($t * 3 + $x->v) % 1000000007;
    }
    foreach ($keep as $k => $v) {
        $t += $k * $v->v;
    }
    return $t;
}
$gens = [];
for ($g = 0; $g < 40; $g++) {
    $gens[$g] = collector($g);
    $gens[$g]->current(); // started: suspended at the first yield
}
gc_collect_cycles();
for ($i = 0; $i < 4000; $i++) {
    $gens[rnd(40)]->send(new Item($i, "g$i"));
    churn(4);
}
$t = 0;
foreach ($gens as $g) {
    $g->send(null);
    $t = ($t + $g->getReturn()) % 1000000007;
}
echo "generators: $t\n";

// 4. SplObjectStorage, WeakMap, WeakReference and ArrayObject (old) with young keys and values; every key is kept
// alive by $keys, so the weak containers keep their entries in PHP too
$store = new SplObjectStorage();
$weak = new WeakMap();
$refs = [];
$ao = new ArrayObject([]);
$keys = [];
gc_collect_cycles();
for ($i = 0; $i < 3000; $i++) {
    $k = new Item($i, "k$i");
    $keys[] = $k;
    $store[$k] = ['n' => $i, 's' => str_repeat('v', $i % 11)];
    $weak[$k] = new Item($i * 2, "w$i");
    if ($i % 10 === 0) {
        $refs[] = WeakReference::create($k);
    }
    $ao[$i % 97] = new Item($i, "ao$i");
    if ($i % 3 === 0) {
        $store->detach($keys[rnd(count($keys))]);
    }
    churn(3);
}
$t = 0;
foreach ($keys as $k) {
    if ($store->contains($k)) {
        $t = ($t + $store[$k]['n'] + strlen($store[$k]['s'])) % 1000000007;
    }
    $t = ($t + $weak[$k]->v + strlen($weak[$k]->s)) % 1000000007;
}
foreach ($refs as $r) {
    $t = ($t + $r->get()->v) % 1000000007;
}
foreach ($ao as $k => $v) {
    $t = ($t + $k * $v->v) % 1000000007;
}
echo "containers: ", count($store), ' ', count($weak), ' ', count($ao), " $t\n";
gc_collect_cycles();
echo "done: ", count($keys), "\n";
