<?php
// phpn-test: native-only (the web target scans the wasm locals conservatively: stale copies delay destructors)
// the end of the program: the global variables that alone hold an object release it, from the last variable to
// the first (until a pass releases nothing), then every other object is destructed in creation order

class D
{
    public $ref;
    public function __construct(public string $n) {}
    public function __destruct() { echo "dtor {$this->n}\n"; }
}

class Holder { public static $keep; }
Holder::$keep = new D('static property');

function keepStatic(): void { static $s; $s = new D('function static'); }
keepStatic();

$g1 = new D('g1');
$g2 = new D('g2');
$g3 = $g1;                       // two variables: not released by the first passes
$arr = [new D('in array')];      // an array: its objects go in creation order
$owner = new D('owner');
$owner->ref = new D('owned');    // released with its owner
$a = new D('cycle a');
$b = new D('cycle b');
$a->ref = $b;
$b->ref = $a;                    // a cycle: each has two references
$last = new D('last');
echo "end\n";
