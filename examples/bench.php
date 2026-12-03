<?php
function fib($n) { return $n < 2 ? $n : fib($n - 1) + fib($n - 2); }
$t = microtime(true);
echo "fib(32) = ", fib(32), "\n";
$t1 = microtime(true);
$sum = 0;
for ($i = 0; $i < 30000000; $i++) { $sum += $i % 7; }
echo "loop sum = $sum\n";
$t2 = microtime(true);
$arr = [];
for ($i = 0; $i < 1000000; $i++) { $arr[] = $i * 2; }
$s = 0;
foreach ($arr as $v) { $s += $v; }
$h = [];
for ($i = 0; $i < 300000; $i++) { $h["key$i"] = $i; }
echo "arrays: $s ", count($h), "\n";
$t3 = microtime(true);
$str = "";
for ($i = 0; $i < 1000000; $i++) { $str .= chr(65 + $i % 26); }
echo "string: ", strlen($str), " ", substr_count_like($str), "\n";
function substr_count_like($s) { $c = 0; $n = strlen($s); for ($i = 0; $i < $n; $i++) if ($s[$i] === 'A') $c++; return $c; }
$t4 = microtime(true);
fprintf_times([$t1 - $t, $t2 - $t1, $t3 - $t2, $t4 - $t3]);
function fprintf_times($ts) { foreach (['fib', 'loop', 'arrays', 'string'] as $i => $n) { printf("  %-7s %.3fs\n", $n, $ts[$i]); } }
