<?php
// copy-on-write with a held reference: both arrays share the element
$a = ['k' => 1, 'z' => 2];
$r = &$a['k'];
$b = $a;
$b['z'] = 20;
$r = 7;
var_dump($a, $b);
// released reference: a copy gets the value
unset($r);
$c = $a;
$c['k'] = 100;
var_dump($a['k'], $c['k']);
var_dump($a);

// path walking (Arr::set style)
function set(array &$array, string $key, $value): void
{
    $keys = explode('.', $key);
    while (count($keys) > 1) {
        $k = array_shift($keys);
        if (!isset($array[$k]) || !is_array($array[$k])) {
            $array[$k] = [];
        }
        $array = &$array[$k];
    }
    $array[array_shift($keys)] = $value;
}
$cfg = ['app' => ['name' => 'x']];
set($cfg, 'app.debug', true);
set($cfg, 'db.mysql.host', 'localhost');
$copy = $cfg;
$copy['app']['name'] = 'changed';
$copy['db']['mysql']['host'] = 'remote';
var_dump($cfg, $copy);

function setRef(array &$data, array $path, $value): void
{
    $ref = &$data;
    foreach ($path as $p) {
        $ref = &$ref[$p];
    }
    $ref = $value;
    unset($ref);
}
$d = [];
setRef($d, ['a', 'b', 'c'], 1);
setRef($d, ['a', 'x'], 2);
$d2 = $d;
$d2['a']['b']['c'] = 99;
var_dump($d, $d2);

// $a[k] = &$x and literals
$x = 1;
$arr = [];
$arr['x'] = &$x;
$arr[] = &$x;
$x = 5;
var_dump($arr);
$arr[0] = 6;
var_dump($x);
$y = 'y';
$lit = [&$x, 'y' => &$y, 3];
$y = 'Y';
$lit[0] = 42;
var_dump($lit, $x);

// builtins over arrays with references
$n = [3, 1, 2];
$p = &$n[1];
$p = 10;
echo implode(',', $n), "\n";
echo json_encode($n), "\n";
var_dump(in_array(10, $n), array_sum($n), count($n), max($n));
print_r($n);
var_export($n);
echo "\n", serialize($n), "\n";
var_dump($n == [3, 10, 2], $n === [3, 10, 2]);
print_r(array_map(fn ($v) => $v * 2, $n));
sort($n);
print_r($n);
foreach ($n as $k => $v) {
    echo "$k=$v ";
}
echo "\n";

// references to object property arrays and static arrays
class Box
{
    public array $items = [];
    public static array $reg = [];
}
$o = new Box();
$e = &$o->items['a']['b'];
$e = 'deep';
$s = &Box::$reg['k'];
$s = 's';
print_r($o);
var_dump($o->items, Box::$reg);

// foreach by reference over an array whose element is a reference
$m = [1, 2, 3];
$q = &$m[0];
foreach ($m as &$v) {
    $v *= 10;
}
unset($v);
var_dump($m, $q);

// by-reference argument with an element reference
function inc(&$v)
{
    $v++;
}
$w = ['n' => 1];
$wr = &$w['n'];
inc($w['n']);
inc($wr);
var_dump($w);

// closures
$counter = ['hits' => 0];
$h = &$counter['hits'];
$f = function () use (&$h) {
    $h++;
};
$f();
$f();
var_dump($counter);

// swap via references
$pair = ['a', 'b'];
$first = &$pair[0];
$second = &$pair[1];
[$first, $second] = [$second, $first];
var_dump($pair);

// array functions keep working
$list = ['x' => 1, 'y' => 2];
$lr = &$list['y'];
$lr = 3;
print_r(array_keys($list));
print_r(array_values($list));
print_r(array_flip($list));
print_r(array_merge($list, ["z" => 4]));
$list2 = $list;
$list2['y'] = 9;
var_dump($list['y']);
unset($lr);
$list3 = $list;
$list3['y'] = 11;
var_dump($list['y'], $list3['y']);
