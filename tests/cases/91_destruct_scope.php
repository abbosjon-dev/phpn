<?php
// phpn-test: native-only (the web target scans the wasm locals conservatively: stale copies delay destructors)
// __destruct runs as soon as the last reference to the object goes away

class D
{
    public function __construct(public string $n) { echo "  ctor {$this->n}\n"; }
    public function __destruct() { echo "  dtor {$this->n}\n"; }
    public function hello(): static { echo "  hello {$this->n}\n"; return $this; }
}

echo "unset:\n";
$a = new D('a');
unset($a);
echo "after unset\n";

echo "null:\n";
$b = new D('b');
$b = null;
echo "after null\n";

echo "reassign:\n";
$c = new D('c1');
$c = new D('c2');
echo "after reassign\n";
$c = 5;
echo "after int\n";

echo "local:\n";
function f(): void
{
    $x = new D('local');
    echo "  in f\n";
}
f();
echo "after f\n";

echo "returned:\n";
function g(): D { return new D('ret'); }
g();
echo "after discarded return\n";
$kept = g();
echo "kept {$kept->n}\n";

echo "temporaries:\n";
new D('stmt');
echo "after new statement\n";
(new D('chain'))->hello()->hello();
echo "after chain\n";
function take(D $d): void { echo "  take {$d->n}\n"; }
take(new D('arg'));
echo "after arg\n";

echo "array elements:\n";
$arr = [new D('e0'), new D('e1'), 'k' => new D('ek')];
unset($arr[1]);
echo "after unset elem\n";
$arr['k'] = null;
echo "after overwrite elem\n";
array_pop($arr);
echo "after pop\n";
$arr = [];
echo "after arr=[]\n";

echo "properties:\n";
class Box { public $v; public $w; }
$box = new Box;
$box->v = new D('pv');
$box->w = new D('pw');
unset($box->v);
echo "after unset prop\n";
$box->w = null;
echo "after null prop\n";
$box->v = new D('pv2');
$box = null;
echo "after box\n";

echo "two references:\n";
$p = new D('shared');
$q = $p;
unset($p);
echo "still alive\n";
$q = null;
echo "after last\n";

echo "exception:\n";
function thrower(): void
{
    $t = new D('in thrower');
    throw new Exception('boom');
}
try {
    thrower();
} catch (Exception $e) {
    echo "caught {$e->getMessage()}\n";
}
echo "after catch\n";

echo "closure:\n";
$obj = new D('captured');
$fn = function () use ($obj) { return $obj->n; };
unset($obj);
echo "  ", $fn(), "\n";
$fn = null;
echo "after closure\n";

echo "loop:\n";
for ($i = 0; $i < 3; $i++) {
    $l = new D("loop$i");
}
echo "after loop\n";
unset($l);
echo "end\n";
