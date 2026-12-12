<?php
// Generators that yield by reference (function &gen()) and foreach (gen() as &$v)

function &gen(array &$arr)
{
    foreach ($arr as $k => &$v) {
        yield $k => $v;
    }
}

$a = [1, 2, 3];
foreach (gen($a) as $k => &$v) {
    $v *= 10;
}
unset($v);
var_dump($a);

// after the loop $v stays a reference to the last element yielded
$a = [1, 2];
foreach (gen($a) as &$v) {
}
$v = 99;
var_dump($a);
unset($v);

// a local variable of the generator
function &counter()
{
    $value = 1;
    while ($value < 5) {
        yield $value;
    }
    return 7;
}
foreach (counter() as &$n) {
    echo $n, "\n";
    $n++;
}
unset($n);
$g = counter();
foreach ($g as &$n) {
    $n += 2;
    echo $n, " ";
}
unset($n);
echo "\n";
var_dump($g->getReturn());

// a value that is not a variable: PHP's notice, the value is yielded
function &notRef()
{
    yield 1 + 2;
    yield;
}
foreach (notRef() as &$q) {
    var_dump($q);
}
unset($q);

// by value: foreach by reference over it throws
function byVal()
{
    yield 1;
}
try {
    foreach (byVal() as &$q) {
    }
} catch (Exception $e) {
    echo get_class($e), ": ", $e->getMessage(), "\n";
}
unset($q);

// array elements (created when missing), properties and static properties
function &elements(array &$arr)
{
    yield $arr[0];
    yield $arr['k'];
}
$b = [10];
foreach (elements($b) as &$e) {
    $e++;
}
unset($e);
var_dump($b);

class W
{
    public $items = [1, 2];
    public $arr = ['a' => 1];
    public $p = 5;
    public static $st = 7;

    public function &it()
    {
        foreach ($this->items as &$i) {
            yield $i;
        }
        yield $this->p;
        yield $this->arr['a'];
        yield self::$st;
    }

    public function &refGen(&$x)
    {
        $x++;
        yield $x;
        $x++;
    }

    public static function &staticGen(&$p)
    {
        yield $p;
    }
}
$w = new W();
foreach ($w->it() as &$i) {
    $i *= 3;
}
unset($i);
var_dump($w->items, $w->p, $w->arr, W::$st);

// a generator method with a by-reference parameter
$z = 1;
$g = $w->refGen($z);
foreach ($g as &$x) {
    $x += 100;
}
unset($x);
var_dump($z);
$p = 1;
foreach (W::staticGen($p) as &$pp) {
    $pp = 'changed';
}
unset($pp);
var_dump($p);
$arr = ['k' => 1];
foreach ($w->refGen($arr['k']) as $_) {
    var_dump($arr['k']);
}
var_dump($arr);

// closures: by-reference parameters, yield by reference of a use (&$x) variable
$cl = function (&$x) {
    $x .= "a";
    yield 1;
    $x .= "b";
};
$s = "";
foreach ($cl($s) as $_) {
    echo "[$s]";
}
echo "[$s]\n";
$cl2 = function &() use (&$s) {
    yield $s;
};
foreach ($cl2() as &$r) {
    $r = "set";
}
unset($r);
var_dump($s);

function takes(&$x)
{
    foreach ((function &() use (&$x) { yield $x; })() as &$r) {
        $r = 'via';
    }
}
$arr = ['x' => 1];
takes($arr['x']);
var_dump($arr);

// the caller's variable outlives the function that passed it
function makeGen()
{
    $local = 0;
    $f = function (&$n) {
        while (true) {
            $n++;
            yield $n;
        }
    };
    return $f($local);
}
$g = makeGen();
foreach ($g as $v) {
    if ($v >= 3) {
        break;
    }
}
var_dump($v);

// current() and send() give values
function &sender()
{
    $x = 1;
    $got = yield $x;
    var_dump($got, $x);
}
$g = sender();
$c = $g->current();
$c = 50;
$g->send('hi');

// a generator over another one by reference
function &inner()
{
    $x = 1;
    yield $x;
    var_dump($x);
}
function &outer()
{
    foreach (inner() as &$i) {
        yield $i;
    }
}
foreach (outer() as &$o) {
    $o = 5;
}
unset($o);

// getIterator() as a generator that yields by reference
class Agg implements IteratorAggregate
{
    public $data = [1, 2, 3];

    public function &getIterator(): Traversable
    {
        foreach ($this->data as $key => &$value) {
            yield $key => $value;
        }
    }
}
$agg = new Agg();
foreach ($agg as &$value) {
    $value *= -1;
}
unset($value);
var_dump($agg->data);

// yield of a call to a function that returns by reference
function &nop(&$var)
{
    return $var;
}
function &viaCall(&$var)
{
    yield nop($var);
}
$var = "foo";
foreach (viaCall($var) as &$varRef) {
    $varRef = "bar";
}
unset($varRef);
var_dump($var);
