<?php
// unset() of a reference variable breaks the link only: the referenced property / variable / element keeps its value

class P
{
    public $prop = 1;
    public array $list = [1, 2];
    public static $count = 0;
}

$o = new P();
$ref = &$o->prop;
$ref = 5;
echo $o->prop, "\n";
unset($ref);
var_dump($o->prop);
$ref = 9; // a new, independent $ref
var_dump($o->prop, $ref);

// two variables
$a = 1;
$b = &$a;
$b = 2;
unset($b);
var_dump($a);
$b = 3;
var_dump($a, $b);
unset($a);
var_dump(isset($a));

// a static property
$s = &P::$count;
$s++;
unset($s);
var_dump(P::$count);

// foreach by reference, then unset
foreach ($o->list as &$v) {
    $v *= 2;
}
unset($v);
print_r($o->list);

// inside a function: locals and by-reference parameters
function f(array &$arr, P $p): void
{
    $arr[] = 'x';
    unset($arr); // detaches the parameter, the caller's array stays
    $arr = ['local'];
    $r = &$p->prop;
    $r = 'from f';
    unset($r);
    $r = 'ignored';
}

$data = [1];
f($data, $o);
print_r($data);
var_dump($o->prop);

// a closure that captured the variable by reference keeps it after unset() in the outer scope
$n = 1;
$inc = function () use (&$n) {
    return ++$n;
};
$inc();
unset($n);
var_dump($inc(), isset($n));

// references created in a loop
$objs = [new P(), new P()];
foreach ($objs as $i => $obj) {
    $p = &$obj->prop;
    $p = "obj $i";
    unset($p);
}
foreach ($objs as $obj) {
    var_dump($obj->prop);
}
