<?php
// func_get_args()/func_num_args(), variadic by-reference parameters, named arguments to built-in functions,
// by-reference parameters with defaults, new static(name: ...), preg_replace()'s $count

function f($a, $b = 2) { var_dump(func_num_args()); var_dump(func_get_args()); }
f(1); f(1, 2, 3);
function g(...$r) { return func_num_args() . ':' . implode(',', func_get_args()) . ':' . func_get_arg(0); }
echo g('x', 'y'), "\n";
echo call_user_func('g', 'a', 'b', 'c'), "\n";
echo implode('|', array_map('g', [1, 2])), "\n";
function h($x) { $x = 'changed'; return func_get_args(); }
var_dump(h('orig', 'extra'));
function addAll(array &...$arrs) { foreach ($arrs as &$a) { $a[] = 'x'; } }
$x = []; $y = [1];
addAll($x, $y);
var_dump($x, $y);
function swap2(&$first, &...$rest) { $first = count($rest); foreach ($rest as $i => $_) { $rest[$i] = $i * 10; } }
$p = 0; $q = 1; $r = 2;
swap2($p, $q, $r);
var_dump($p, $q, $r);
class K {
    public function m($a) { return func_get_args(); }
    public static function s() { return func_num_args(); }
    public function inc(int &...$nums) { foreach ($nums as $k => $n) { $nums[$k] = $n + 1; } return count($nums); }
}
var_dump((new K())->m(1, 2, 3), K::s(1, 2));
$i = 1; $j = 5;
var_dump((new K())->inc($i, $j), $i, $j);
$cl = function ($a) { return func_get_args(); };
var_dump($cl(7, 8));
$cl2 = function (&...$refs) { $refs[0] = 'set'; };
$z = null;
$cl2($z);
var_dump($z);

var_dump(str_getcsv('a,"b",c', escape: ''));
var_dump(json_encode(['a' => 1, 'b' => '/'], flags: JSON_UNESCAPED_SLASHES));
var_dump(htmlspecialchars('<a href="x">', double_encode: false));
var_dump(array_slice([1, 2, 3, 4], 1, preserve_keys: true));
var_dump(preg_match('/(b)/', 'abc', $m, flags: PREG_OFFSET_CAPTURE), $m);
var_dump(defined('NOPE'));
if (!defined('MY_C')) {
    define('MY_C', 42);
}
var_dump(MY_C);

class I
{
    public static function p(string $s, int $flags = 0, ?array $d = null, int &$i = 0, bool $ev = true, array &$refs = [], ?bool &$q = null): mixed
    {
        $i++;
        $refs[] = $s;
        return [$s, $i, $refs, $q];
    }
}
var_dump(I::p('x'));
$k = 5;
var_dump(I::p('y', 0, null, $k), $k);
function refDefault(int &$i = 3) { return ++$i; }
var_dump(refDefault());
$g = function (&$z = 7) { return ++$z; }; var_dump($g());

class NA
{
    public function __construct(public string $doc = 'd', public int $n = 1) {}
    public static function make(string $s): static
    {
        return new static(n: 5, doc: $s);
    }
}
class NB extends NA {}
class NC
{
    public function __construct(public int $x = 0, public int $y = 0) {}
}
print_r(NA::make('a'));
echo "\n";
print_r(NB::make('b'));
echo "\n";
$cls = 'NC';
print_r(new $cls(y: 3));
echo "\n";
print_r(new $cls(1, y: 4));
echo "\n";
var_dump(preg_replace('/a/', 'b', 'banana', -1, $cnt), $cnt);
var_dump(preg_replace_callback('/n/', fn ($m) => 'N', 'banana', 1, $c2), $c2);
var_dump(preg_replace_callback_array(['/a/' => fn () => 'A', '/b/' => fn () => 'B'], ['abc', 'aab'], -1, $c3), $c3);
var_dump(mb_stristr('Hello WÖRLD', 'wö'), mb_strrchr('a/b/c', '/'), mb_strrichr('aXbxc', 'x', true));
