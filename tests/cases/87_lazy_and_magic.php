<?php
// Property reads, magic methods, lazy proxies and static initializers, compared with PHP

class M {
    public function __construct(private string $n) {}
    public function __get($p) { echo "get {$this->n}->$p\n"; return strlen($p); }
    public function __isset($p) { echo "isset {$this->n}->$p\n"; return $p !== 'none'; }
}

// operands are read left to right
$a = new M('a');
$b = new M('b');
echo $a->x + $b->yy, "\n";
echo $a->one . $b->two . $a->three, "\n";
var_dump([$b->p => $a->q]);

// isset() / ?? / empty() on a magic property ask __isset first
var_dump(isset($a->foo));
var_dump(isset($a->none));
var_dump($a->none ?? 'default');
var_dump($a->some ?? 'default');
var_dump(empty($a->abc));

// a lazy proxy: magic on the proxy, guards shared with the real instance
class P {
    public int $id = 0;
    public function __get($n) { echo "P::__get($n)\n"; return $this->$n ?? "no $n"; }
    public function __set($n, $v) { echo "P::__set($n)\n"; $this->$n = $v; }
}
$r = new ReflectionClass(P::class);
$proxy = $r->newLazyProxy(function ($o) { echo "init\n"; $p = new P(); $p->id = 7; return $p; });
var_dump($proxy->id);
var_dump($proxy->missing);
$proxy->dyn = 3;
var_dump($r->isUninitializedLazyObject($proxy));

$ghost = $r->newLazyGhost(function ($o) { echo "ghost init\n"; $o->id = 9; });
foreach ($ghost as $k => &$v) {
    $v++;
}
unset($v);
var_dump($ghost->id);

// array_splice() with an object replacement casts it to an array
$arr = [1, 2, 3];
$o = new stdClass();
$o->x = 'X';
$o->y = 'Y';
array_splice($arr, 1, 1, $o);
print_r($arr);

// static variables with any initializer (PHP 8.3)
function next_id() { echo "next_id\n"; return 100; }
function counter() {
    static $n = next_id();
    static $list = [counter_base(), 2];
    return $n++ . '/' . count($list);
}
function counter_base() { return 1; }
echo counter(), ' ', counter(), ' ', counter(), "\n";

// ReflectionProperty::__toString
class Q {
    public int $a = 1;
    protected ?string $b = null;
    public readonly int $d;
    public private(set) string $e = 'e';
    private static array $c = [1, 2];
    public function __construct() { $this->d = 4; }
}
foreach ((new ReflectionClass(Q::class))->getProperties() as $p) {
    echo $p;
}
$q = new Q();
$q->dyn = 1;
echo new ReflectionProperty($q, 'dyn');
