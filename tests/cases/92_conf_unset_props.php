<?php
// reading a declared, untyped property after unset(): __get / __isset, else "Undefined property" (not the typed-property Error)
class A { public $p = 1; }
$a = new A; unset($a->p);
var_dump(isset($a->p));
var_dump($a->p);
class B { public $p = 1; function __get($n) { return "magic $n"; } function __isset($n) { echo "isset $n\n"; return true; } }
$b = new B; unset($b->p);
var_dump(isset($b->p), $b->p);
class C extends ArrayObject { public $prop = 1; }
$c = new C([], ArrayObject::ARRAY_AS_PROPS); unset($c->prop);
var_dump($c->prop ?? 'none');
class A2 { public $p = 1; public int $t; function f() { unset($this->p); var_dump($this->p ?? 'q'); return $this->p; } }
$a = new A2;
var_dump($a->f());
try { var_dump($a->t); } catch (Error $e) { echo $e->getMessage(), "\n"; }
var_dump(isset($a->t));
class G2 { public $p = 1; function __get($n) { echo "get $n\n"; return $this->$n; } function go() { unset($this->p); return $this->p; } }
var_dump((new G2)->go());
$x = new A2; unset($x->p); $x->p .= 'a'; var_dump($x->p);
$y = new A2; unset($y->p); $y->p++; var_dump($y->p);
class M { public $c = 'x'; function run() { unset($this->c); $this->c .= 'y'; var_dump($this->c); unset($this->c); var_dump(isset($this->c), $this->c); } }
(new M)->run();
