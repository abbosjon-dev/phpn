<?php
$arr = ['k' => 1, 'z' => 2];
$r = &$arr['k'];
$r = 5;
var_dump($arr);
$b = $arr;
$r = 9;
var_dump($b['k'], $arr['k']);
$a = [];
$q = &$a[];
$q = 'x';
$n = [];
$p = &$n['x']['y'];
$p = 3;
var_dump($a, $n);
class O { public $list = []; }
$o = new O;
$e = &$o->list['a'];
$e = 1;
var_dump($o);
function f(&$x) { $x++; }
f($arr['z']);
var_dump($arr);
foreach ($arr as $k => &$v) { $v *= 2; }
unset($v);
var_dump($arr);
