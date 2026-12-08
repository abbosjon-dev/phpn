<?php
// Incremental GC: arrays changed in place while a collection is in progress -- big tables that are reallocated as
// they grow (large blocks, moved during marking), nested arrays written through references, sorting and splicing
// (memmove/qsort inside the runtime: stores the generated code never sees), copy-on-write copies, unset holes.
putenv('PHPN_GC=incremental');
putenv('PHPN_GC_THRESHOLD=262144');
putenv('PHPN_GC_STEP=4096');
putenv('PHPN_GC_PAUSE=0');
gc_collect_cycles();

final class Item
{
    public function __construct(public int $n, public array $data = [])
    {
    }
}

function sig(array $a): int
{
    $h = 0;
    array_walk_recursive($a, function ($v, $k) use (&$h) {
        $s = is_object($v) ? 'o' . $v->n : (string)$v;
        $h = ($h * 33 + crc32($k . '=' . $s)) % 1000000007;
    });
    return $h;
}

// a hash table that keeps growing (its entry block is reallocated several times while marking runs)
$map = [];
for ($i = 0; $i < 20000; $i++) {
    $map["k$i"] = new Item($i, ['sq' => $i * $i, 's' => "v$i"]);
    if ($i % 1000 === 0) {
        $map["k$i"]->data['big'] = range(0, 300); // large blocks inside
    }
}
echo "map: ", count($map), " ", sig(array_slice($map, 0, 50)), "\n";

// nested arrays written in place, and an array property written through a reference
$tree = ['a' => ['b' => ['c' => []]]];
$holder = new Item(0);
$ref = &$holder->data;
for ($i = 0; $i < 3000; $i++) {
    $tree['a']['b']['c'][] = new Item($i);
    if ($i % 3 === 0) {
        $tree['a']['b']['c'][$i]->data[] = str_repeat('r', $i % 50);
    }
    $ref["r$i"] = [$i, new Item(-$i)];
    if ($i % 4 === 0) {
        unset($ref['r' . ($i >> 1)]);
    }
    $tmp = array_fill(0, 10, "t$i"); // garbage
}
echo "tree: ", count($tree['a']['b']['c']), " ", sig($tree), " ", count($holder->data), " ", sig($holder->data), "\n";

// in-place sorts and splices of arrays of objects
$list = [];
for ($i = 0; $i < 5000; $i++) {
    $list[] = new Item(($i * 7919) % 5000, ['x' => $i]);
}
for ($r = 0; $r < 6; $r++) {
    usort($list, fn ($a, $b) => $r % 2 ? $a->n <=> $b->n : $b->n <=> $a->n);
    array_splice($list, 100 + $r, 50, [new Item(90000 + $r), new Item(91000 + $r)]);
    $list = array_merge(array_slice($list, 37 * ($r + 1)), array_slice($list, 0, 37 * ($r + 1))); // deterministic reorder (no unseeded shuffle)
    $copy = $list; // copy-on-write: one of the two is separated by the next write
    $copy[0] = new Item(-1);
    $list[] = $copy[1];
}
usort($list, fn ($a, $b) => $a->n <=> $b->n ?: $a->data <=> $b->data);
echo "list: ", count($list), " ", $list[0]->n, " ", $list[count($list) - 1]->n, " ", sig(array_slice($list, 0, 100)), "\n";

// holes: unset half, then refill, while old values become garbage
foreach (array_keys($map) as $j => $k) {
    if ($j % 2) {
        unset($map[$k]);
    }
}
for ($i = 0; $i < 10000; $i++) {
    $map["n$i"] = ['item' => $map['k' . (2 * ($i % 10000))] ?? null, 'i' => $i];
}
$sum = 0;
foreach ($map as $v) {
    $sum += is_array($v) ? ($v['item'] instanceof Item ? $v['item']->n : 0) + $v['i'] : $v->n;
}
echo "holes: ", count($map), " $sum\n";

// a packed array of strings growing past many collections, then emptied from the front
$q = [];
for ($i = 0; $i < 30000; $i++) {
    $q[] = "item-$i-" . str_repeat('q', $i % 20);
    if ($i % 3 === 2) {
        array_shift($q);
    }
}
echo "queue: ", count($q), " ", $q[0], " ", end($q), " ", crc32(implode(',', array_slice($q, 0, 500))), "\n";
