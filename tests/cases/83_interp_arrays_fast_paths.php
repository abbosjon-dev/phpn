<?php
// eval() interpreter and array runtime fast paths: appends to packed arrays (growth past the size where entry tables
// become mappings of their own, which grow without copying), reads and foreach with prefetching (arrays shorter and
// longer than the prefetch distance), nested dimension writes, foreach mutating the array it walks, element
// references, copy-on-write separations, and array_slice() starting directly at its offset.

$nl = str_repeat("\n", count($argv) + 1); // nothing below is known at compile time: it runs in the interpreter
eval($nl . <<<'PHP'
// ---- appends and reads around the prefetch distance and across table growth ----
foreach ([0, 1, 31, 32, 33, 64, 1000, 9000, 70000] as $n) {
    $a = [];
    for ($i = 0; $i < $n; $i++) { $a[] = $i * 3; }
    $s = 0;
    for ($i = 0; $i < count($a); $i++) { $s += $a[$i]; }
    $f = 0;
    foreach ($a as $k => $v) { $f += $k ^ $v; }
    echo $n, ': ', count($a), ' ', $s, ' ', $f, ' ', $n ? $a[$n - 1] : '-', "\n";
}

// a big array grown by appends, copied, written, shrunk and freed repeatedly
$keep = [];
for ($r = 0; $r < 4; $r++) {
    $big = [];
    for ($i = 0; $i < 300000; $i++) { $big[] = $i; }
    $copy = $big;              // shares the table
    $copy[] = -1;              // separates: $big keeps its length
    $big[5] = 'five';
    $keep[] = $copy;
    echo count($big), ' ', count($copy), ' ', $big[5], ' ', $copy[5], ' ', $copy[300000], ' ', array_sum(array_slice($big, -3)), "\n";
}
$keep[0][] = 'x';
echo count($keep[0]), ' ', count($keep[1]), ' ', $keep[3][299999], "\n";
unset($keep, $big, $copy);

// a big array of strings and arrays (scanned entries) grown past 2 MB, then collected
$t = [];
for ($i = 0; $i < 120000; $i++) { $t[] = $i % 3 ? "s$i" : [$i, "n$i"]; }
gc_collect_cycles();
$c = 0;
foreach ($t as $v) { $c += is_array($v) ? $v[0] : strlen($v); }
echo count($t), ' ', $c, ' ', $t[119999], ' ', $t[119997][1], "\n";
unset($t);
gc_collect_cycles();

// ---- holes, deletions and string keys stop the packed fast paths ----
$a = [1, 2, 3, 4, 5];
unset($a[4]);
$a[] = 6;                  // key 5, not 4
unset($a[1]);
$a[] = 7;
echo json_encode($a), ' ', $a[0], ' ', $a[6] ?? 'none', "\n";
$h = ['x' => 1];
for ($i = 0; $i < 40; $i++) { $h[] = $i; }
echo count($h), ' ', $h[39], ' ', array_key_last($h), "\n";
$neg = [-5 => 'a'];
$neg[] = 'b';
echo json_encode(array_keys($neg)), "\n";

// ---- nested dimension writes ----
$m = [];
foreach (range(0, 199) as $i) { $m[$i % 7][] = $i; }
$m[3][0] = 'first';
$m[9]['k'][] = 'deep';
$m[9]['k'][] = 'deeper';
echo count($m), ' ', count($m[0]), ' ', $m[3][0], ' ', $m[6][27], ' ', json_encode($m[9]), "\n";
$grid = array_fill(0, 3, array_fill(0, 3, 0));
$row = $grid[1];
for ($y = 0; $y < 3; $y++) for ($x = 0; $x < 3; $x++) $grid[$y][$x] += $y * 3 + $x;
echo json_encode($grid), ' ', json_encode($row), "\n";

// ---- counters by string key ----
$cnt = [];
for ($i = 0; $i < 5000; $i++) {
    $key = 'k' . ($i % 37);
    $cnt[$key] = ($cnt[$key] ?? 0) + 1;
}
$cnt['12'] = 'int key';
echo count($cnt), ' ', $cnt['k0'], ' ', $cnt['k36'], ' ', $cnt[12], ' ', json_encode(array_slice(array_keys($cnt), -2)), "\n";

// ---- foreach mutating the array it walks ----
$a = [1, 2, 3];
foreach ($a as $k => $v) {
    if ($k === 0) { $a[] = 4; $a[1] = 20; }
    echo $v, ' ';
}
echo '| ', json_encode($a), "\n";
$a = range(1, 50);
foreach ($a as $k => &$v) {
    $v *= 2;
    if ($k === 45) { $a[] = 1000; }
}
unset($v);
echo count($a), ' ', $a[0], ' ', $a[49], ' ', $a[50], "\n";
$a = range(1, 40);
foreach ($a as $k => $v) { unset($a[$k + 1]); }
echo count($a), ' ', json_encode(array_slice($a, 0, 5)), "\n";

// ---- element references ----
$a = range(0, 99);
$r = &$a[50];
$b = $a;                   // copy: the reference element stays shared, the others are separated
$r = 'ref';
$b[51] = 'b only';
echo $a[50], ' ', $b[50], ' ', $a[51], ' ', $b[51], "\n";
$s = 0;
foreach ($a as $v) { if (is_int($v)) $s += $v; }
$v = 'not an element';
echo $s, ' ', $a[50], ' ', $a[99], "\n";
unset($r, $b); // the reference element has no other holder now (array_slice() then copies its value)
$sl = array_slice($a, 49, 3);
$sl[1] = 'slice';
echo json_encode($sl), ' ', $a[50], "\n";
$c = $a;
$c[50] = 'c';
echo $a[50], ' ', $c[50], "\n";
function addAll(array &$arr, $n) { for ($i = 0; $i < $n; $i++) { $arr[] = $i; } }
$x = [];
addAll($x, 100);
$y = $x;
addAll($y, 5);
echo count($x), ' ', count($y), ' ', $y[104], "\n";

// ---- array_slice ----
$p = range(10, 29);
echo json_encode(array_slice($p, 5, 3)), json_encode(array_slice($p, -2)), json_encode(array_slice($p, 18, 10)),
    json_encode(array_slice($p, 25)), json_encode(array_slice($p, 3, 2, true)), json_encode(array_slice($p, 2, -16)),
    json_encode(array_slice($p, 0, 0)), json_encode(array_slice($p, -30, 2)), "\n";
$holes = $p;
unset($holes[2], $holes[7]);
echo json_encode(array_slice($holes, 2, 3)), json_encode(array_slice($holes, 2, 3, true)), "\n";
$mixed = ['a' => 1, 5 => 2, 'b' => 3, 9 => 4, 'c' => 5];
echo json_encode(array_slice($mixed, 1, 3)), json_encode(array_slice($mixed, 1, 3, true)), json_encode(array_slice($mixed, -1)), "\n";
$big = range(0, 99999);
$sl = array_slice($big, 99990);
rsort($sl);
echo json_encode($sl), ' ', count(array_slice($big, 50000, 50001)), "\n";
PHP);
