<?php
// references, static variables, by-reference arguments, variadics and named arguments in code made at run time

$nl = str_repeat("\n", count($argv) + 1); // nothing below is known at compile time

function compiled_inc(int &$n, int $by = 1): void { $n += $by; }
function compiled_named(string $greeting, string $name = 'world', string $punct = '!'): string { return "$greeting, $name$punct"; }

$shared = 1;
eval($nl . <<<'PHP'
// references between local variables, array elements and object properties
$a = 1;
$b = &$a;
$b++;
echo "a=$a\n";
$arr = [1, 2, 3];
$r = &$arr[1];
$r = 20;
$copy = $arr;       // the referenced element stays shared with the copy, as in PHP
$r = 200;
echo implode(',', $arr), ' ', implode(',', $copy), "\n";
unset($r);
$o = new stdClass();
$o->v = 5;
$p = &$o->v;
$p *= 3;
echo "o->v={$o->v}\n";

// foreach by reference, and the dangling reference after it
$nums = [1, 2, 3];
foreach ($nums as &$n) { $n *= 10; }
unset($n);
echo implode(',', $nums), "\n";
$nested = ['x' => [1, 2], 'y' => [3]];
foreach ($nested as $k => &$list) { $list[] = $k; }
unset($list);
echo json_encode($nested), "\n";

// the caller's variables: reading and writing them by reference
$s = &$shared;
$s += 41;

// by-reference arguments: interpreted and compiled functions, both directions
function interp_swap(&$x, &$y) { [$x, $y] = [$y, $x]; }
$i = 'left'; $j = 'right';
interp_swap($i, $j);
echo "$i $j\n";
$cnt = 5;
compiled_inc($cnt);
compiled_inc($cnt, 10);
echo "cnt=$cnt\n";
$m = [];
preg_match_all('/\d+/', 'a1b22c333', $m);
echo implode('|', $m[0]), "\n";
$data = ['b' => 2, 'a' => 1, 'c' => 3];
ksort($data);
echo implode(',', array_keys($data)), "\n";
function add_item(array &$list, $item) { $list[] = $item; return count($list); }
$items = ['first'];
echo add_item($items, 'second'), ' ', implode(',', $items), "\n";
$deep = ['k' => ['n' => 1]];
compiled_inc($deep['k']['n'], 4);
echo $deep['k']['n'], "\n";

// static variables in functions and methods (each function has its own)
function counter() { static $c = 0; static $log = []; $c++; $log[] = $c; return implode('', $log); }
counter(); counter();
echo counter(), "\n";
class Ids { public static function next() { static $id = 100; return ++$id; } }
Ids::next();
echo Ids::next(), "\n";
$closureStatic = function () { static $calls = 0; return ++$calls; };
$closureStatic(); $closureStatic();
echo $closureStatic(), "\n";

// global
$gv = 'global value';
function read_global() { global $gv; $gv .= '!'; return $gv; }
echo read_global(), ' ', $gv, "\n";

// variadics: plain, typed, by reference, spread of arrays and of string-keyed arrays
function sum(int ...$xs) { return array_sum($xs); }
echo sum(), ' ', sum(1, 2, 3), ' ', sum(...[4, 5], ...[6]), "\n";
function tagged(string $tag, ...$rest) { return $tag . ':' . implode('/', $rest) . ':' . count($rest); }
echo tagged('t', 'a', 'b'), "\n";
function incr_all(&...$refs) { foreach ($refs as &$r) { $r++; } }
$p1 = 1; $p2 = 2;
incr_all($p1, $p2);
echo "$p1 $p2\n";
function kw(...$args) { return json_encode($args); }
echo kw(1, 2, x: 3, y: 4), "\n";

// named arguments: reordered, skipping defaults, on compiled functions, constructors and methods
function box(int $w = 1, int $h = 1, string $unit = 'cm') { return "{$w}x{$h}$unit"; }
echo box(h: 5), ' ', box(unit: 'in', w: 3), ' ', box(2, unit: 'mm'), "\n";
echo compiled_named(name: 'phpn', greeting: 'Hello'), "\n";
echo str_pad(string: 'x', length: 5, pad_string: '-', pad_type: STR_PAD_BOTH), "\n";
class Pt { public function __construct(public int $x = 0, public int $y = 0) {} public function with(int ...$c) { return json_encode($c); } }
$pt = new Pt(y: 7);
echo $pt->x, ',', $pt->y, ' ', $pt->with(a: 1, b: 2), "\n";
echo json_encode(array_fill(start_index: 2, count: 2, value: 'v')), "\n";
try { box(depth: 3); } catch (Error $e) { echo get_class($e), ': ', $e->getMessage(), "\n"; }

// default values that are expressions and constants, nullable and union types
const LIMIT = 3;
function defaults($a = LIMIT * 2, $b = [1, 2], ?string $c = null, int|string $d = 'd') { return json_encode([$a, $b, $c, $d]); }
echo defaults(), ' ', defaults(c: 'C', d: 4), "\n";
try { (function (int $x) { return $x; })('nope'); } catch (TypeError $e) { echo "TypeError\n"; }
PHP);
echo "shared=$shared\n";

// a closure made by eval, called from compiled code with variadic arguments
$appender = eval($nl . 'return function (array $to, string ...$vals) { foreach ($vals as $v) { $to[] = strtoupper($v); } return $to; };');
echo implode(',', $appender(['A'], 'b', 'c')), "\n";
