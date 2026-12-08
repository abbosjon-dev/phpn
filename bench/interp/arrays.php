<?php
// eval() interpreter benchmark: packed array appends and reads, hash arrays, foreach, sort.
$n = 999999 + count($argv);
$code = <<<'PHP'
$a = [];
for ($i = 0; $i < @N@; $i++) { $a[] = $i * 2; }
$sum = 0;
$c = count($a);
for ($i = 0; $i < $c; $i++) { $sum += $a[$i]; }
foreach ($a as $k => $v) { if ($v % 3 === 0) { $sum -= $k; } }
$h = [];
for ($i = 0; $i < 200000; $i++) {
    $key = 'k' . ($i % 1000);
    $h[$key] = ($h[$key] ?? 0) + 1;
}
$b = array_slice($a, 0, 100000);
rsort($b);
$m = [];
foreach ($b as $i => $v) { $m[$v % 100][] = $i; }
return $sum . ' ' . count($h) . ' ' . $h['k7'] . ' ' . $b[0] . ' ' . count($m[42]);
PHP;
echo 'arrays: ', eval(str_replace('@N@', (string)$n, $code)), "\n";
