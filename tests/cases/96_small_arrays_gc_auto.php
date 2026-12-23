<?php
// phpn-test: skip-mode PHPN_GC_STRESS (the phases build megabytes of arrays: a full collection every few allocations
// takes minutes; the test drives the mode switches with a 1 MB threshold and a 256 KB nursery instead)
// Small arrays (up to 4 elements) keep their entries and hash index in the array's own block, and the default
// collector mode switches between stop-the-world and generational collection by itself. Here: small arrays that
// grow out of their block (packed and hashed), lose elements, are copied, sorted, referenced and iterated; then a
// program whose phases change what pays off: a big heap built once, a steady stream of short-lived data, a phase
// that stores young data all over the old heap, and the stream again. A wrong switch (an old block not seen as old,
// a protected page left behind, a young value only an old array holds) would lose data or crash. Real PHP ignores
// the variables.
putenv('PHPN_GC=auto');
putenv('PHPN_GC_THRESHOLD=1048576');
putenv('PHPN_GC_AUTO_MIN=1048576');
putenv('PHPN_GC_NURSERY=262144');
gc_collect_cycles();

// --- small arrays
$p = [1, 2, 3];
$p[] = 4;
$q = $p;
$p[] = 5; // leaves the block; $q is a separate copy
var_dump($p, $q);
$h = ['a' => 1, 'b' => 2, 'c' => 3, 'd' => 4];
$h2 = $h;
$h['e'] = 5;
unset($h['a']);
$h['a'] = 0;
var_dump($h, $h2, array_keys($h), isset($h2['e']));
$m = [3 => 'x', 1 => 'y'];
$m['k'] = 'z';
ksort($m);
var_dump($m);
$u = ['x' => 1, 'y' => 2];
unset($u['x'], $u['y']);
$u['z'] = 3;
$u[] = 4;
var_dump($u, count($u));
$r = [1, 2];
$ref = &$r[1];
$ref = 20;
$r[] = 3;
$r[] = 4;
$r[] = 5;
$ref = 200;
var_dump($r);
unset($ref);
$it = ['p' => 1, 'q' => 2, 'r' => 3];
next($it);
$it['s'] = 4;
$it['t'] = 5;
var_dump(current($it), key($it));
$st = ['b' => 2, 'a' => 1, 'c' => 3];
asort($st);
$st2 = array_reverse($st, true);
var_dump($st, $st2, array_flip($st), array_merge($st, ['d' => 4, 'e' => 5]));
var_dump(serialize(['a' => [1, 2], 'b' => ['x' => null]]), unserialize(serialize($h)) == $h);
$nest = [];
for ($i = 0; $i < 6; $i++) {
    $nest[] = ['i' => $i, 'sq' => $i * $i, 'tag' => "t$i"];
    if ($i % 2) $nest[$i]['odd'] = true;
    if ($i % 3 == 0) $nest[$i]['more'] = [$i, $i + 1, $i + 2, $i + 3, $i + 4];
}
var_dump($nest[3], json_encode($nest));
usort($nest, fn ($a, $b) => $b['sq'] <=> $a['sq']);
var_dump(array_column($nest, 'tag'));

// --- collector phases
final class Item
{
    public array $log = [];

    public function __construct(public int $id, public string $name, public array $attrs)
    {
    }
}

$seed = 7;
$rnd = function (int $n) use (&$seed): int {
    $seed = ($seed * 1103515245 + 12345) & 0x7fffffff;
    return ($seed >> 8) % $n;
};
$items = [];
for ($i = 0; $i < 30000; $i++) {
    $items[] = new Item($i, "item-$i", ['c' => $i % 7, 'tags' => ['t' . ($i % 5), 't' . ($i % 3)]]);
}
$sum = 0;
$stream = function (int $n) use (&$items, $rnd, &$sum): void {
    for ($k = 0; $k < $n; $k++) {
        $rows = [];
        for ($j = 0; $j < 8; $j++) {
            $it = $items[$rnd(count($items))];
            $rows[] = ['id' => $it->id, 'label' => strtoupper($it->name) . '/' . $it->attrs['c']];
        }
        usort($rows, fn ($a, $b) => $a['id'] <=> $b['id']);
        $sum = ($sum * 31 + strlen(implode(',', array_column($rows, 'label')))) % 1000003;
    }
};
$stream(6000);
echo "stream 1: $sum\n";
// young data stored all over the old heap
for ($k = 0; $k < 60000; $k++) {
    $it = $items[$rnd(count($items))];
    $it->log[] = ['k' => $k, 's' => str_repeat('v', $k % 9)];
    if (count($it->log) > 3) array_shift($it->log);
    if ($k % 7 == 0) $it->attrs['extra'] = [$k, "e$k"];
}
$n = 0;
foreach ($items as $it) {
    foreach ($it->log as $l) $n += $l['k'] + strlen($l['s']);
    if (isset($it->attrs['extra'])) $n += $it->attrs['extra'][0] + strlen($it->attrs['extra'][1]);
}
echo "old heap: $n\n";
$stream(6000);
echo "stream 2: $sum\n";
// the old heap is replaced half way
for ($i = 0; $i < 30000; $i += 2) {
    $items[$i] = new Item($i, "new-$i", ['c' => 1, 'tags' => []]);
}
$stream(3000);
$n = 0;
foreach ($items as $it) $n += $it->id + strlen($it->name) + count($it->attrs['tags']) + count($it->log);
echo "stream 3: $sum $n\n";
// data that outlives a nursery but not the next round (json_decode() of a big document in a loop, with nurseries of
// 2 MB): the major collections free most of what the minor ones promoted, and the mode goes back to stop-the-world
$items = $nest = null;
putenv('PHPN_GC_NURSERY=2097152');
$doc = [];
for ($i = 0; $i < 6000; $i++) {
    $doc[] = ['id' => $i, 'name' => "r$i", 'tags' => ['a' . ($i % 3), 'b'], 'meta' => ['n' => $i * 2, 'x' => null]];
}
$text = json_encode($doc);
$t = 0;
for ($round = 0; $round < 16; $round++) {
    $back = json_decode($text, true);
    foreach ($back as $r) $t += $r['id'] + count($r['tags']) + $r['meta']['n'];
    $back[$round]['tags'][] = 'c';
    $t += count($back[$round]['tags']) + strlen($back[$round * 7]['name']);
}
echo "rounds: $t ", count($back), "\n";
