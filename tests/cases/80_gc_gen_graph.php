<?php
// Generational GC (PHPN_GC=generational, runtime/gc.c): minor collections trace only the blocks allocated since the
// last collection, plus the old blocks written since (the remembered set, recorded by page protection). This test
// promotes a graph to the old generation, then keeps storing freshly allocated (young) objects, arrays and strings
// into it -- object properties, array elements, nested arrays, references, globals, static variables -- while a
// tiny nursery makes minor collections run every few hundred allocations. A store the remembered set missed would
// free a live young block: the checksums would change or the program would crash. Real PHP ignores the variables.
putenv('PHPN_GC=generational');
putenv('PHPN_GC_NURSERY=65536');
putenv('PHPN_GC_THRESHOLD=1048576');
putenv('PHPN_GC_ADAPT=0');
gc_collect_cycles(); // applies the settings

final class Node
{
    public ?Node $left = null;
    public ?Node $right = null;
    public array $bag = [];
    public mixed $any = null;

    public function __construct(public int $id, public string $label)
    {
    }
}

$seed = 11;
function rnd(int $n): int
{
    global $seed;
    $seed = ($seed * 1103515245 + 12345) & 0x7fffffff;
    return ($seed >> 8) % $n;
}

// garbage that keeps the minor collections coming
function churn(int $n): int
{
    $t = 0;
    for ($i = 0; $i < $n; $i++) {
        $tmp = ['k' => str_repeat('g', 10 + $i % 40), 'v' => [$i, $i * 2, (string)$i]];
        $t += strlen($tmp['k']) + count($tmp['v']);
    }
    return $t;
}

function sum(array $nodes): int
{
    $s = 0;
    foreach ($nodes as $n) {
        $s = ($s * 31 + $n->id + strlen($n->label)) % 1000000007;
        if ($n->left !== null) {
            $s = ($s + $n->left->id * 7 + strlen($n->left->label)) % 1000000007;
        }
        if ($n->right !== null) {
            $s = ($s + $n->right->id * 13) % 1000000007;
        }
        foreach ($n->bag as $k => $v) {
            $s = ($s + strlen((string)$k) + (is_array($v) ? count($v) + array_sum(array_map('strlen', $v)) : strlen((string)$v))) % 1000000007;
        }
        if ($n->any instanceof Node) {
            $s = ($s + $n->any->id) % 1000000007;
        } elseif (is_string($n->any)) {
            $s = ($s + strlen($n->any)) % 1000000007;
        }
    }
    return $s;
}

// the old generation: 2000 nodes, promoted by a full collection
$old = [];
for ($i = 0; $i < 2000; $i++) {
    $old[] = new Node($i, "old-$i");
}
gc_collect_cycles();
echo "old: ", sum($old), "\n";

// 1. young objects stored into properties of old objects (the only reference to them)
for ($round = 0; $round < 20; $round++) {
    for ($k = 0; $k < 100; $k++) {
        $n = $old[rnd(2000)];
        $y = new Node(10000 + $round * 100 + $k, str_repeat('y', 1 + rnd(30)) . "-$round");
        $y->left = new Node(20000 + $k, "leaf-$k-$round"); // young -> young
        $n->left = $y;
        $n->any = rnd(2) ? $y->left : "s-$round-$k-" . str_repeat('z', rnd(50));
        churn(30);
    }
}
echo "properties: ", sum($old), "\n";

// 2. young arrays and strings stored into array properties of old objects, and into nested arrays
for ($round = 0; $round < 20; $round++) {
    for ($k = 0; $k < 100; $k++) {
        $n = $old[rnd(2000)];
        $n->bag["r$round"] = ['a' . rnd(1000), str_repeat('b', rnd(20)), "c$k"];
        $n->bag[$k % 7] = "v-$round-$k";
        if (count($n->bag) > 12) {
            unset($n->bag["r" . ($round - 3)]);
        }
        churn(20);
    }
}
echo "arrays: ", sum($old), "\n";

// 3. an old array of nodes: young nodes stored into its elements, replacing old ones
for ($i = 0; $i < 3000; $i++) {
    $j = rnd(2000);
    $fresh = new Node(50000 + $i, "fresh-$i");
    $fresh->right = $old[rnd(2000)]; // young -> old
    $old[$j]->right = $fresh;          // old -> young
    if ($i % 3 === 0) {
        $old[$j] = $fresh;             // the old array itself now points to a young node
    }
    churn(10);
}
echo "elements: ", sum($old), "\n";

// 4. references: old reference cells (shared by two closures) and old array elements written through a reference
function cell(): array
{
    $v = null;
    return [function ($x) use (&$v): void { $v = $x; }, function () use (&$v) { return $v; }];
}
$pairs = [];
$cells = [];
for ($i = 0; $i < 500; $i++) {
    $pairs[] = cell();
    $cells[$i] = "cell-$i";
}
gc_collect_cycles(); // the closures, their reference cells and the arrays are old now
for ($i = 0; $i < 4000; $i++) {
    [$set] = $pairs[rnd(500)];
    $set(new Node(70000 + $i, "ref-$i"));
    if ($i % 400 === 0) {
        foreach ($cells as $j => &$c) {
            if ($j % 10 === $i % 7) {
                $c = ['young', str_repeat('r', rnd(10)), $i];
            }
        }
        unset($c);
    }
    churn(5);
}
$s = 0;
foreach ($pairs as [, $get]) {
    $c = $get();
    $s = ($s * 7 + ($c instanceof Node ? $c->id + strlen($c->label) : 0)) % 1000000007;
}
foreach ($cells as $c) {
    $s = ($s * 7 + (is_array($c) ? $c[2] + strlen($c[1]) : strlen($c))) % 1000000007;
}
echo "references: $s\n";

// 5. globals and static variables hold young values
$g_list = [];
function remember(Node $n): int
{
    global $g_list;
    static $keep = [];
    static $count = 0;
    $keep[$count % 50] = $n;
    $count++;
    $g_list[$count % 30] = [$n, "g-$count"];
    $t = 0;
    foreach ($keep as $k) {
        $t += $k->id;
    }
    return $t;
}
$t = 0;
for ($i = 0; $i < 3000; $i++) {
    $t = ($t + remember(new Node($i, str_repeat('s', $i % 13)))) % 1000000007;
    churn(5);
}
$g = 0;
foreach ($g_list as [$n, $label]) {
    $g += $n->id + strlen($label) + strlen($n->label);
}
echo "statics: $t globals: $g\n";

// 6. a long young chain hanging from one old node: the chain is promoted bit by bit while it grows
$anchor = $old[0];
$anchor->left = null;
for ($i = 0; $i < 5000; $i++) {
    $c = new Node(90000 + $i, "chain-$i");
    $c->left = $anchor->left;
    $anchor->left = $c;
    churn(2);
}
$len = 0;
$sumc = 0;
for ($c = $anchor->left; $c !== null; $c = $c->left) {
    $len++;
    $sumc = ($sumc + $c->id * strlen($c->label)) % 1000000007;
}
echo "chain: $len $sumc\n";
gc_collect_cycles();
echo "final: ", sum($old), "\n";
