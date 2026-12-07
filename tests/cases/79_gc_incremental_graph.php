<?php
// Incremental GC (PHPN_GC=incremental, runtime/gc.c): marking runs in small steps between the program's
// allocations, and stores into the heap meanwhile are caught by the write barrier (page protection). This test
// keeps a large object graph alive and rewires it all the time -- subtrees moved between parents, references
// dropped and re-added, cycles created and broken -- while tiny steps (PHPN_GC_STEP) and a small threshold keep a
// collection in progress almost all the time. A missed store would free a live object: the checksums would change
// or the program would crash. Real PHP ignores the variables.
putenv('PHPN_GC=incremental');
putenv('PHPN_GC_THRESHOLD=262144');
putenv('PHPN_GC_STEP=4096');
putenv('PHPN_GC_PAUSE=0');
gc_collect_cycles(); // applies the settings

final class Node
{
    /** @var Node[] */
    public array $kids = [];
    public ?Node $parent = null;
    public ?Node $peer = null;
    public array $payload;

    public function __construct(public int $id)
    {
        $this->payload = ['id' => $id, 'name' => "node-$id", 'tags' => ['t' . ($id % 5), 't' . ($id % 7)]];
    }
}

$seed = 7;
function rnd(int $n): int
{
    global $seed;
    $seed = ($seed * 1103515245 + 12345) & 0x7fffffff;
    return ($seed >> 8) % $n;
}

function checksum(Node $root): int
{
    $sum = 0;
    $seen = [];
    $stack = [$root];
    while ($stack) {
        $n = array_pop($stack);
        if (isset($seen[$n->id])) {
            continue;
        }
        $seen[$n->id] = true;
        $sum = ($sum * 31 + $n->id + strlen($n->payload['name']) + count($n->payload['tags'])) % 1000000007;
        if ($n->peer !== null) {
            $sum = ($sum + $n->peer->id) % 1000000007;
        }
        foreach ($n->kids as $k) {
            $stack[] = $k;
        }
    }
    return $sum * 1000 + count($seen) % 1000;
}

// a tree of 3000 nodes, every node also reachable from $all
$root = new Node(0);
$all = [$root];
for ($i = 1; $i < 3000; $i++) {
    $p = $all[rnd(count($all))];
    $n = new Node($i);
    $n->parent = $p;
    $p->kids[] = $n;
    $all[] = $n;
}
echo "built: ", checksum($root), "\n";

// rewire while collections are running; garbage (strings, arrays) keeps the steps coming
$garbage = 0;
for ($round = 0; $round < 40; $round++) {
    for ($k = 0; $k < 150; $k++) {
        $a = $all[1 + rnd(count($all) - 1)];
        $b = $all[rnd(count($all))];
        // do not make a node its own ancestor
        $x = $b;
        $ok = true;
        while ($x !== null) {
            if ($x === $a) {
                $ok = false;
                break;
            }
            $x = $x->parent;
        }
        if ($ok) {
            // move subtree $a under $b: the only link to it is first removed, then stored elsewhere
            $old = $a->parent;
            $old->kids = array_values(array_filter($old->kids, fn ($c) => $c !== $a));
            $a->parent = $b;
            $b->kids[] = $a;
        }
        // cycles through peers, made and broken
        $c = $all[rnd(count($all))];
        $a->peer = $c;
        $c->peer = $a;
        if (rnd(3) === 0) {
            $a->peer = null;
        }
        $a->payload['tags'][] = str_repeat(chr(97 + $round % 26), 1 + rnd(40));
        if (count($a->payload['tags']) > 6) {
            $a->payload['tags'] = array_slice($a->payload['tags'], -3);
        }
        $tmp = [];
        for ($t = 0; $t < 20; $t++) {
            $tmp[] = ['k' => $t, 'v' => str_repeat('g', 30 + $t)];
        }
        $garbage += count($tmp);
    }
    // a detached island: only a local variable points to it during the collection, then it is linked in
    $island = new Node(10000 + $round);
    for ($j = 0; $j < 30; $j++) {
        $m = new Node(20000 + $round * 100 + $j);
        $m->parent = $island;
        $island->kids[] = $m;
        $m->peer = $island; // a cycle
    }
    $s = str_repeat('x', 5000) . $round; // allocations: steps run while $island is only on the stack
    $host = $all[rnd(count($all))];
    $island->parent = $host;
    $host->kids[] = $island;
    $all[] = $island;
    foreach ($island->kids as $m) {
        $all[] = $m;
    }
    if ($round % 8 === 7) {
        echo "round $round: ", checksum($root), "\n";
    }
}

// drop half of the graph (subtrees cut off) and check what is left
foreach ($root->kids as $i => $k) {
    if ($i % 2 === 1) {
        unset($root->kids[$i]);
    }
}
$all = null;
for ($i = 0; $i < 2000; $i++) {
    $junk = str_repeat('j', 100) . $i;
}
echo "after cut: ", checksum($root), "\n";
echo "garbage: $garbage\n";
