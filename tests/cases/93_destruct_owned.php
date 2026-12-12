<?php
// __destruct of objects held by one variable (the compiler's owning variables, src/Compiler/OwnVars.php): the
// destructor runs at the overwrite, the unset, the return, in PHP's order; and the cases that must not take that path

class D
{
    public $inner = null;
    public function __construct(public string $name) { echo "make {$this->name}\n"; }
    public function __destruct() { echo "drop {$this->name}\n"; }
    public function hello(): string { return "hello {$this->name}"; }
    public function rename(string $n): void { $this->setName($n); }
    private function setName(string $n): void { $this->name = $n; }
}

// overwritten in a loop, then unset
for ($i = 0; $i < 3; $i++) {
    $o = new D("loop$i");
    echo $o->hello(), "\n";
}
echo "after loop\n";
unset($o);
echo "after unset\n";

// a function's locals: destructed at the return, after the return value, in the order of the variables
function scoped(string $tag): string
{
    $a = new D("$tag-a");
    $b = new D("$tag-b");
    $b->rename("$tag-b2");
    return $a->hello() . ' / ' . $b->hello();
}
echo scoped('s'), "\n";

// a parameter holding a temporary comes first (PHP destroys the variables in order)
function withParam(D $p): void
{
    $l = new D('local');
    echo "in withParam {$p->name} {$l->name}\n";
}
withParam(new D('param'));
echo "after withParam\n";

// a property holding another object: the outer destructor first, then the inner one
$outer = new D('outer');
$outer->inner = new D('inner');
$outer = null;
echo "after outer\n";

// a constructor that keeps $this: not the fast path, still PHP's behaviour
class Registered extends D
{
    public static array $all = [];
    public function __construct(string $name) { parent::__construct($name); self::$all[] = $this; }
}
$r = new Registered('reg');
$r = null;
echo "reg still registered: ", count(Registered::$all), "\n";
Registered::$all = [];
echo "after clearing the registry\n";

// a method that returns $this (fluent): not the fast path
class Fluent extends D
{
    public function with(string $n): static { $this->name = $n; return $this; }
}
$f = new Fluent('fluent');
$f->with('fluent2');
$f = null;
echo "after fluent\n";

// an override in the subclass that lets $this go
class Leaky extends D
{
    public static $kept = null;
    public function hello(): string { self::$kept = $this; return 'leaked'; }
}
$k = new Leaky('leaky');
echo $k->hello(), "\n";
$k = null;
echo "leaky kept: ", Leaky::$kept->name, "\n";
Leaky::$kept = null;
echo "after leaky\n";

// a copy of the variable: the other holder keeps it
$x = new D('shared');
$y = $x;
$x = null;
echo "x dropped\n";
$y = null;
echo "y dropped\n";

// a destructor that keeps $this alive: it runs once
class Phoenix extends D
{
    public static $saved = null;
    public function __destruct() { echo "phoenix {$this->name}\n"; self::$saved = $this; }
}
$p = new Phoenix('bird');
$p = new Phoenix('bird2');
echo "saved: ", Phoenix::$saved->name, "\n";
Phoenix::$saved = null;
echo "after phoenix\n";

// a destructor that throws, from an overwrite
class Thrower
{
    public function __destruct() { throw new RuntimeException('from destructor'); }
}
try {
    $t = new Thrower();
    $t = null;
    echo "not reached\n";
} catch (RuntimeException $e) {
    echo "caught: ", $e->getMessage(), "\n";
}

// temporaries
new D('temp');
echo "after temp\n";
echo (new D('call'))->hello(), "\n";
echo "after call\n";

// recursion: each frame's own object
function depth(int $n): int
{
    $o = new D("depth$n");
    $r = $n > 0 ? depth($n - 1) : 0;
    return $r + strlen($o->name);
}
echo depth(2), "\n";

// a function with try/finally
function guarded(): void
{
    $g = new D('guard');
    try {
        echo "work\n";
        $g = new D('guard2');
    } finally {
        echo "finally\n";
    }
}
guarded();
echo "after guarded\n";

// captured by a closure: the closure holds it
function captured(): Closure
{
    $c = new D('captured');
    return function () use ($c) { return $c->name; };
}
$fn = captured();
echo $fn(), "\n";
$fn = null;
echo "after closure\n";

// a global variable that a function reaches with `global`
function touch_global(): void
{
    global $gv;
    echo "global sees {$gv->name}\n";
}
$gv = new D('global');
touch_global();
$gv = new D('global2');
echo "after global\n";
$gv = null; // (bound by `global`: PHP's shutdown destructs it after the other variables)
echo "end\n";
