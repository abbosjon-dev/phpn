<?php
// Typed properties bound to references: writes through the reference are checked against the
// property's type (coercive mode here), errors for readonly / uninitialized properties.

class T
{
    public int $i = 1;
    public ?string $s = null;
    public float $f = 1.5;
    public int|string $u = 0;
    public array $list = [];
    public int $uninit;
    public readonly int $ro;
    public bool $flag = false;

    public function __construct() { $this->ro = 9; }
}

function show(string $label, callable $fn)
{
    try {
        $fn();
        echo "$label: ok\n";
    } catch (Error $e) {
        echo "$label: ", get_class($e), ': ', $e->getMessage(), "\n";
    }
}

$t = new T;
$i = &$t->i;
$i = '15';
var_dump($t->i);
show('string to int', function () use (&$i) { $i = 'abc'; });
var_dump($t->i);
show('array to int', function () use (&$i) { $i = []; });
show('null to int', function () use (&$i) { $i = null; });
var_dump($t->i);
$i += 5;
var_dump($t->i);

// increment past the maximum
$t->i = PHP_INT_MAX;
show('increment', function () use (&$i) { $i++; });
var_dump($t->i);
$t->i = PHP_INT_MIN;
show('decrement', function () use (&$i) { $i--; });

// a nullable string
$s = &$t->s;
$s = 12;
var_dump($t->s);
$s = null;
var_dump($t->s);
show('array to ?string', function () use (&$s) { $s = [1]; });

// float accepts int
$f = &$t->f;
$f = 3;
var_dump($t->f);

// the reference is created first, the type applies to later writes
$x = 'text';
show('bind wrong type', function () use ($t, &$x) { $t->i = &$x; });
$x = 33;
$t->i = &$x;
show('bound variable to string', function () use (&$x) { $x = 'nope'; });
var_dump($x);
$x = '44';
var_dump($t->i, $x);

// union type
$u = &$t->u;
$u = 'str';
var_dump($t->u);
$u = 2.0;
var_dump($t->u);
show('array to int|string', function () use (&$u) { $u = []; });

// array elements of a typed array property are not typed
$el = &$t->list['k'];
$el = 'anything';
print_r($t->list);
show('replace array', function () use ($t) { $l = &$t->list; $l = 'not an array'; });

// readonly and uninitialized properties
show('ref to readonly', function () use ($t) { $r = &$t->ro; });
show('bind readonly', function () use ($t) { $v = 1; $t->ro = &$v; });
show('ref to uninitialized', function () use ($t) { $r = &$t->uninit; });
show('foreach readonly', function () use ($t) { foreach ($t as $k => &$v) {} });

// a reference shared by two typed properties
$a = new T;
$b = new T;
$a->i = &$b->i;
$shared = &$a->i;
$shared = '7';
var_dump($a->i, $b->i);
show('shared to string', function () use (&$shared) { $shared = 'x'; });

// unset() of the property removes its type from the reference
$c = new T;
$cr = &$c->flag;
unset($c->flag);
$cr = 'free now';
var_dump($cr);

// by-reference parameters
function setStr(&$v) { $v = 'string value'; }
function setNum(&$v) { $v = '123'; }
$d = new T;
show('param string', function () use ($d) { setStr($d->i); });
setNum($d->i);
var_dump($d->i);
setNum($d->s);
var_dump($d->s);
