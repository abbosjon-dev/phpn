<?php
// foreach by reference over array properties and over objects, foreach into properties, and
// list()/[] destructuring by reference into variables, properties and static properties.

class Bag
{
    public $a = 1;
    public $b = 2;
    protected $c = 3;
    private $d = 4;
    public array $arr = ['x' => 1, 'y' => 2];
    public $nested = [[1, 2], [3, 4]];
    public static $st;

    public function doubleAll()
    {
        foreach ($this as $k => &$v) {
            if (is_int($v)) {
                $v *= 2;
            }
        }
    }
    public function dump() { return [$this->a, $this->b, $this->c, $this->d]; }
}

$bag = new Bag;

// foreach by reference over an array property
foreach ($bag->arr as $k => &$v) {
    $v = "$k=$v";
}
unset($v);
print_r($bag->arr);

// nested arrays in a property, by reference at two levels
foreach ($bag->nested as &$row) {
    foreach ($row as &$cell) {
        $cell *= 10;
    }
    unset($cell);
}
unset($row);
print_r($bag->nested);

// foreach by reference over an object: visible properties only
foreach ($bag as $k => &$v) {
    if (is_int($v)) {
        $v += 100;
    }
}
unset($v);
print_r($bag->dump());
$bag->doubleAll();
print_r($bag->dump());

// dynamic properties too
$o = new stdClass;
$o->p = 1;
$o->q = 2;
foreach ($o as &$v) {
    $v = $v * 3;
}
unset($v);
var_dump($o->p, $o->q);

// the reference stays after the loop
foreach ($o as &$last) {}
$last = 'last';
var_dump($o->q);
unset($last);

// foreach into a property and into a static property
$target = new stdClass;
foreach (['one', 'two'] as $target->value) {}
var_dump($target->value);
$src = [10, 20, 30];
foreach ($src as &$target->ref) {}
$target->ref = 'tail';
print_r($src);
foreach ([7, 8] as Bag::$st) {}
var_dump(Bag::$st);
$src2 = ['a', 'b'];
foreach ($src2 as $i => &Bag::$st) {
    Bag::$st = strtoupper(Bag::$st);
}
print_r($src2);

// list() / [] by reference
$arr = [1, [2, 3], 'k' => 4];
[0 => &$first, 1 => [, &$third], 'k' => &$kv] = $arr;
$first = 'F';
$third = 'T';
$kv = 'K';
print_r($arr);
list($plain, list(&$second)) = $arr;
$second = 'S';
$plain = 'not linked';
print_r($arr);

// into properties and static properties
$p = new stdClass;
$data = ['a' => 1, 'b' => 2];
['a' => &$p->a, 'b' => &Bag::$st] = $data;
$p->a = 'via prop';
Bag::$st = 'via static';
print_r($data);

// a list over a property array
$bag2 = new Bag;
[&$ax, &$ay] = $bag2->nested;
$ax[] = 'pushed';
print_r($bag2->nested[0]);

// foreach with a list by reference
$pairs = [[1, 2], [3, 4]];
foreach ($pairs as [&$l, $r]) {
    $l = $l + $r;
}
unset($l);
print_r($pairs);
$holder = new stdClass;
$holder->rows = [['n' => 1], ['n' => 2]];
foreach ($holder->rows as ['n' => &$num]) {
    $num *= 5;
}
unset($num);
print_r($holder->rows);

// missing elements are created as null
$empty = [];
[0 => &$m1, 'key' => &$m2] = $empty;
var_dump($empty);
