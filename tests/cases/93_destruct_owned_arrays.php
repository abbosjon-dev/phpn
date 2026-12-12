<?php
// __destruct of objects held by the elements of one array variable (owning array variables, src/Compiler/OwnVars.php):
// an overwritten or unset element, the array overwritten or unset, the function's return; and what must not take
// that path

class D
{
    public function __construct(public string $name) { echo "make {$this->name}\n"; }
    public function __destruct() { echo "drop {$this->name}\n"; }
    public function hello(): string { return "hello {$this->name}"; }
}

$a = [];
$a['x'] = new D('x1');
$a['y'] = new D('y1');
$a[] = new D('n0');
echo $a['x']->hello(), ' ', count($a), ' ', array_key_first($a), ' ', array_key_last($a), "\n";
$a['x'] = new D('x2');
echo "after overwrite\n";
unset($a['y']);
echo "after unset\n";
echo isset($a['y']) ? "y set\n" : "y gone\n";
$a['x']->name = 'x2b';
echo implode(',', array_keys($a)), "\n";
$a = [];
echo "after reset\n";

// a sliding window, many objects (each destructed when it leaves the window)
$w = [];
for ($i = 0; $i < 6; $i++) {
    $w[] = new D("w$i");
    if (count($w) > 2) {
        unset($w[array_key_first($w)]);
    }
}
echo "window: ", count($w), "\n";
unset($w);
echo "after window\n";

// a function's array: its objects go at the return, in order
function pool(): int
{
    $p = [];
    for ($i = 0; $i < 3; $i++) {
        $p["k$i"] = new D("pool$i");
    }
    return count($p);
}
echo pool(), "\n";

// an element copied out: the copy keeps it
function copied(): D
{
    $c = [];
    $c[0] = new D('copied');
    $c[1] = new D('other');
    return $c[0];
}
$kept = copied();
echo "kept {$kept->name}\n";
$kept = null;

// a value that is not a fresh object: the array is no longer owned (PHP's behaviour all the same)
$shared = new D('shared');
$m = [];
$m[0] = new D('m0');
$m[1] = $shared;
$m[0] = new D('m0b');
unset($m[1]);
echo "shared still here: {$shared->name}\n";
$m = null;
$shared = null;

// iterated: not owned
$it = [];
$it[] = new D('it0');
$it[] = new D('it1');
foreach ($it as $k => $o) {
    echo "$k {$o->name}\n";
}
unset($o);
$it = [];
echo "after iteration\n";
echo "end\n";
