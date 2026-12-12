<?php
// phpn-test: native-only (the web target scans the wasm locals conservatively: stale copies delay destructors)
// garbage cycles: destructed and freed by gc_collect_cycles(), which returns how many values it freed

class Node
{
    public $other;
    public array $list = [];
    public function __construct(public string $n) {}
    public function __destruct() { echo "dtor {$this->n}\n"; }
}

class Plain
{
    public $other;
}

echo "self cycle:\n";
$a = new Node('self');
$a->other = $a;
unset($a);
echo "unset done\n";
var_dump(gc_collect_cycles());

echo "two nodes:\n";
$x = new Node('x');
$y = new Node('y');
$x->other = $y;
$y->other = $x;
$x = $y = null;
echo "nulled\n";
var_dump(gc_collect_cycles());

echo "cycle without destructors:\n";
$p = new Plain;
$q = new Plain;
$p->other = $q;
$q->other = $p;
unset($p, $q);
var_dump(gc_collect_cycles());

echo "through an array:\n";
$n = new Node('arr');
$n->list[] = $n;
unset($n);
var_dump(gc_collect_cycles());

echo "nothing to collect:\n";
$live = new Node('live');
$live->other = $live;
var_dump(gc_collect_cycles());

echo "a cycle holding an acyclic object:\n";
$c = new Node('c');
$c->other = $c;
$c->list[] = new Node('held by c');
unset($c);
var_dump(gc_collect_cycles());
echo "end\n";
