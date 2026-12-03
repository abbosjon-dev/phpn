<?php
function salom(string $ism = "Mehmon", string $belgi = "!"): string {
    return "Salom, $ism$belgi";
}
echo salom(), " ", salom("Ali"), " ", SALOM("Vali", "?"), "\n";

function qosh(int|float ...$sonlar) { return array_sum($sonlar); }
echo qosh(), " ", qosh(1, 2, 3), " ", qosh(1.5, 2), "\n";

function ikkilantir(array &$arr) { foreach ($arr as $k => $v) { $arr[$k] = $v * 2; } $arr[] = 0; }
$m = [1, 2, 3];
ikkilantir($m);
echo implode(",", $m), "\n";

function swap(&$a, &$b) { $t = $a; $a = $b; $b = $t; }
$p = 1; $q = 2; swap($p, $q); echo "$p $q\n";
$pair = ['x', 'y']; swap($pair[0], $pair[1]); echo implode($pair), "\n";

function hisoblagich() { static $n = 0; $n++; return $n; }
hisoblagich(); hisoblagich(); echo hisoblagich(), "\n";

$g = 100;
function globalni_oz() { global $g; $g += 5; return $g; }
echo globalni_oz(), " ", $g, "\n";

function fact($n) { return $n <= 1 ? 1 : $n * fact($n - 1); }
echo fact(20), " ", fact(21), "\n";

$kopaytir = 3;
$f = function ($x) use ($kopaytir) { return $x * $kopaytir; };
$kopaytir = 100; // closure eski qiymatni oladi
echo $f(5), "\n";
$g2 = fn($x) => $x + $kopaytir;
echo $g2(1), "\n";
echo implode(",", array_map(fn($x) => $x ** 2, [1, 2, 3, 4])), "\n";
echo implode(",", array_filter([1, 2, 3, 4, 5, 6], fn($x) => $x % 2 == 0)), "\n";
echo array_reduce([1, 2, 3, 4], fn($acc, $x) => $acc + $x, 10), "\n";
$people = [['n' => 'Zafar', 'a' => 30], ['n' => 'Aziz', 'a' => 25], ['n' => 'Bobur', 'a' => 30]];
usort($people, fn($a, $b) => $b['a'] <=> $a['a'] ?: strcmp($a['n'], $b['n']));
echo implode(" ", array_column($people, 'n')), "\n";
function kvadrat($x) { return $x * $x; }
echo implode(",", array_map('kvadrat', [1, 2, 3])), " ", implode(",", array_map('strtoupper', ['a', 'b'])), "\n";
echo call_user_func('salom', 'CUF'), " ", call_user_func_array('qosh', [1, 2, 3]), "\n";
$adder = function ($a) { return function ($b) use ($a) { return $a + $b; }; };
echo $adder(10)(5), "\n";
$counter = function () { static $c = 0; return ++$c; };
$counter(); echo $counter(), "\n";
$fns = [];
for ($i = 0; $i < 3; $i++) { $fns[] = fn() => $i * 10; }
foreach ($fns as $fn) echo $fn(), " ";
echo "\n";
echo (function () { return "darhol chaqirildi"; })(), "\n";
$compose = fn($f, $g) => fn($x) => $f($g($x));
$inc = fn($x) => $x + 1;
$dbl = fn($x) => $x * 2;
echo $compose($inc, $dbl)(5), "\n";
function defaults($a, $b = [1, 2], $c = PHP_INT_MAX, $d = null) { return count($b) . ($d ?? 'null') . $c; }
echo defaults(1), "\n";
var_dump(function_exists('salom'), function_exists('strlen'), function_exists('yoq'));
const KATTA = 1000;
define('KICHIK', 1);
echo KATTA + KICHIK, "\n";
function rekursiv_massiv($n) { if ($n == 0) return []; $r = rekursiv_massiv($n - 1); $r[] = $n; return $r; }
echo implode(",", rekursiv_massiv(5)), "\n";
