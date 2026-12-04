<?php
// arrays: packed array fill, sort, associative map updates, array functions
mt_srand(42);
$a = [];
for ($i = 0; $i < 300000; $i++) {
    $a[] = mt_rand(0, 1000000);
}
sort($a);
$check = $a[0] + $a[1000] + $a[150000] + $a[299999];

$counts = [];
foreach ($a as $v) {
    $k = 'k' . ($v % 5000);
    $counts[$k] = ($counts[$k] ?? 0) + 1;
}
ksort($counts);
arsort($counts);
$top = array_slice($counts, 0, 5, true);

$m = array_map(fn ($x) => $x * 2, array_filter($a, fn ($x) => $x % 3 === 0));
$sum = array_sum($m);
$u = count(array_unique(array_map(fn ($x) => $x % 10007, $a)));
usort($a, fn ($x, $y) => ($y % 1000) <=> ($x % 1000) ?: $x <=> $y);

echo "arrays: check=$check keys=" . count($counts) . ' top=' . implode(',', array_keys($top))
    . " sum=$sum uniq=$u first=" . $a[0] . "\n";
