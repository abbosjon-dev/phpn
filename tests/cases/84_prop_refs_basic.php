<?php
// References to object properties: $a = &$obj->p, $obj->p = &$x, elements of array properties,
// by-reference arguments, unset() and clone of referenced properties.

class Box
{
    public $v = 1;
    public $w;
    public array $list = [3, 1, 2];
    public array $map = ['k' => ['n' => 1]];
    private $secret = 's';

    public function &secretRef() { return $this->secret; }
    public function secret() { return $this->secret; }
    public function bindSecret(&$x) { $this->secret = &$x; }
}

function bump(&$x) { $x++; }
function setTo(&$x, $v) { $x = $v; }

$b = new Box;

// $a = &$obj->p
$a = &$b->v;
$a = 10;
var_dump($b->v);
$b->v = 11;
var_dump($a);
$a .= '!';
var_dump($b->v);

// $obj->p = &$x
$x = 'x1';
$b->w = &$x;
$x = 'x2';
var_dump($b->w);
$b->w = 'x3';
var_dump($x);

// rebinding breaks the old link
$y = 'y1';
$b->w = &$y;
$x = 'changed';
var_dump($b->w);

// property to property
$c = new Box;
$c->v = &$b->v;
$c->v = 'both';
var_dump($b->v, $a);

// elements of array properties
$e = &$b->map['k']['n'];
$e = 42;
print_r($b->map);
$new = &$b->map['fresh'][];
$new = 'appended';
print_r($b->map);
$l = &$b->list[1];
$l = 100;
print_r($b->list);

// dynamic properties
$o = new stdClass;
$d = &$o->dyn;
var_dump($o);
$d = 'dyn value';
var_dump($o->dyn);
$o->other = &$d;
$o->other = 'via other';
var_dump($o->dyn);

// by-reference parameters
$b->v = 5;
bump($b->v);
var_dump($a);
$z = 5;
$b->v = &$z;
bump($b->v);
var_dump($z);
setTo($o->made, 'made');
var_dump($o->made);
sort($b->list);
print_r($b->list);
preg_match('/(\w)(\d)/', 'a1', $b->w);
print_r($b->w);
var_dump($y);
array_push($b->list, 'pushed');
var_dump(count($b->list), array_pop($b->list));
$o->stack = [1, 2];
array_unshift($o->stack, 0);
print_r($o->stack);

// private properties through methods
$s = &$b->secretRef();
$s = 'changed secret';
var_dump($b->secret());
$t = 'bound';
$tr = &$t;
$b->bindSecret($t);
$t = 'bound later';
var_dump($b->secret());

// unset() of a referenced property
$q = new Box;
$qr = &$q->v;
unset($q->v);
$qr = 'only the variable';
var_dump(isset($q->v), $qr);
$q->v = 'again';
var_dump($qr, $q->v);

// clone keeps shared references, copies the rest
$m = new Box;
$mr = &$m->v;
$n = clone $m;
$mr = 'shared by both';
var_dump($m->v, $n->v);
$n->w = 'only clone';
var_dump($m->w);
unset($mr);
$p = clone $m;
$m->v = 'after unset';
var_dump($p->v);

// copy-on-write of an array property holding a reference
$arr = $b->list;
$f = &$b->list[0];
$f = 'first';
var_dump($arr[0], $b->list[0]);

// references inside arrays stored in properties survive assignment
$g = 1;
$o->arr = [&$g];
$g = 2;
var_dump($o->arr[0]);

// compound assignment and increment through the reference
$h = new Box;
$hr = &$h->v;
$hr += 5;
$h->v *= 2;
$hr++;
--$h->v;
var_dump($h->v, $hr);

// get_object_vars / (array) keep the values
$i = new Box;
$ir = &$i->v;
$ir = 'via ref';
$vars = get_object_vars($i);
var_dump($vars['v']);
$cast = (array) $i;
var_dump($cast['v']);
var_dump($i == clone $i);
