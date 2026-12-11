<?php
// References to properties and static properties inside eval() (the interpreter).
class P { public $a = 1; public $b = 2; public array $arr = ['k' => 1]; public static $s = 5; public int $i = 0; }
eval(<<<'PHP'
$p = new P;
$r = &$p->a; $r = 'ra'; var_dump($p->a);
$x = 7; $p->b = &$x; $x = 8; var_dump($p->b);
$s = &P::$s; $s = 6; var_dump(P::$s);
$y = 1; P::$s = &$y; $y = 2; var_dump(P::$s);
$e = &$p->arr['k']; $e = 99; var_dump($p->arr);
foreach ($p->arr as &$v) { $v++; } unset($v); var_dump($p->arr);
$ri = &$p->i;
try { $ri = 'abc'; } catch (TypeError $t) { echo $t->getMessage(), "\n"; }
$ri = '42'; var_dump($p->i);
$list = [1, [2, 3]];
[&$q, [, &$w]] = $list; $q = 'q'; $w = 'w'; var_dump($list);
$m = ['x' => 1, 'y' => 2];
foreach ($m as $k => &$p->b) {} var_dump($p->b);
foreach ([[1, 2], [3, 4]] as [&$aa, $bb]) { $aa *= 2; } var_dump($aa, $bb);
$o = new P; foreach ($o as $k => &$val) { if (is_int($val)) $val += 100; } unset($val); var_dump($o);
preg_match('/(\d+)/', 'ab12', $p->b); var_dump($p->b);
$c = clone $p; $r = 'shared'; var_dump($c->a);
unset($p->a); $r = 'gone'; var_dump(isset($p->a));
function inc(&$z) { $z++; }
inc(P::$s); var_dump(P::$s);
inc($p->i); var_dump($p->i);
PHP);
