<?php
// phpn-test: native-only (the web target scans the wasm locals conservatively: stale copies delay destructors)
// the order of destructors: an object before what it references (depth first), arrays in element order

class D
{
    public array $kids = [];
    public ?D $next = null;
    public function __construct(public string $n) {}
    public function __destruct() { echo "dtor {$this->n}\n"; }
}

echo "tree:\n";
$root = new D('root');
$root->kids = [new D('kid1'), new D('kid2')];
$root->kids[0]->kids[] = new D('grandkid');
$root = null;
echo "after tree\n";

echo "chain:\n";
$head = new D('c1');
$head->next = new D('c2');
$head->next->next = new D('c3');
unset($head);
echo "after chain\n";

echo "array:\n";
$list = [new D('a1'), new D('a2'), new D('a3')];
$list = null;
echo "after array\n";

echo "nested function:\n";
function inner(): D { $tmp = new D('inner tmp'); return new D('inner ret'); }
function outer(): void
{
    $x = inner();
    echo "outer has {$x->n}\n";
}
outer();
echo "after outer\n";

echo "destructor that creates and drops:\n";
class Maker
{
    public function __destruct()
    {
        echo "maker dtor\n";
        $t = new D('made in dtor');
        echo "maker dtor end\n";
    }
}
$m = new Maker;
unset($m);
echo "after maker\n";

echo "end\n";
