<?php
// $o->p op= v, $o->p++ where the property is missing, unset or inaccessible: __get, then __set
class Bag
{
    private array $values = ['a' => 1, 's' => 'x'];
    private $hidden = 10;
    public $gone = 5;

    public function __construct() { unset($this->gone); }
    public function __get($name) { echo "get $name\n"; return $this->values[$name] ?? $this->$name ?? null; }
    public function __set($name, $value) { echo "set $name = ", var_export($value, true), "\n"; $this->values[$name] = $value; }
}

$b = new Bag();
$b->a += 2;
$b->a++;
++$b->a;
$b->a--;
var_dump($b->a);
$b->s .= 'yz';
var_dump($b->s);
var_dump($b->a *= 3);
var_dump($b->a++);
var_dump(++$b->a);
$b->hidden += 1;
$b->gone .= '!';
$b->n ??= 7;

// without __get: a plain read and write of the property
class Plain { public $v = 1; }
$p = new Plain();
$p->v += 41;
$p->v++;
var_dump($p->v);
