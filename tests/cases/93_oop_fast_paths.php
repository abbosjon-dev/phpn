<?php
// Object fast paths that must behave exactly like the generic code: property writes through the inline cache
// (typed, readonly, asymmetric visibility, references, unset() + __set, coercion), calls bound at compile time
// (private, final, no override, typed parameters, null receivers, eval()'d subclasses), static:: inline caches,
// rebound closures, the shared empty array, magic methods, dynamic properties.

class T
{
    public int $i = 0;
    public float $f = 0.0;
    public ?string $s = null;
    public $u = 1;
    public readonly int $ro;
    public private(set) int $ps = 0;
    public array $a = [];

    public function __construct()
    {
        $this->ro = 5;
    }
}

function writes(T $t, $v): void
{
    try {
        $t->i = $v;
        echo 'i=', var_export($t->i, true), "\n";
    } catch (TypeError $e) {
        echo get_class($e), ': ', $e->getMessage(), "\n";
    }
}

$t = new T();
for ($k = 0; $k < 3; $k++) {   // warm the inline caches, then hit them with every kind of value
    foreach ([1, '2', 3.0, 'x', null, 4.5, true] as $v) {
        writes($t, $v);
    }
}
$t->f = 3;             // int -> float coercion
var_dump($t->f);
$t->f += 1;
var_dump($t->f);
$t->s = 'a';
$t->s .= 'b';
var_dump($t->s);
try {
    $t->ro = 6;
} catch (Error $e) {
    echo $e->getMessage(), "\n";
}
try {
    $t->ps = 6;
} catch (Error $e) {
    echo $e->getMessage(), "\n";
}
try {
    $t->ps++;
} catch (Error $e) {
    echo $e->getMessage(), "\n";
}
$r = &$t->i;          // the slot becomes a reference to a typed property
for ($k = 0; $k < 3; $k++) {
    $t->i = $k + 10;
    $t->i++;
}
var_dump($r);
try {
    $t->i = 'nope';
} catch (TypeError $e) {
    echo $e->getMessage(), "\n";
}
try {
    $r = 'nope';
} catch (TypeError $e) {
    echo $e->getMessage(), "\n";
}
unset($r);
$t2 = new T();
$t3 = new T();
$t2->a[] = 1;
var_dump($t3->a, $t2->a, [] === $t3->a);

class M
{
    public $p = 1;
    public array $log = [];

    public function __set($n, $v)
    {
        $this->log[] = "set $n";
    }

    public function __get($n)
    {
        $this->log[] = "get $n";
        return 42;
    }
}

$m = new M();
for ($k = 0; $k < 3; $k++) {
    $m->p = $k;            // declared: no __set
    if ($k === 1) {
        unset($m->p);      // now __set / __get
    }
}
echo $m->p, ' ', implode(',', $m->log), "\n";
$m->p2 = 1;
echo $m->p2, ' ', implode(',', $m->log), "\n";

$o = new stdClass();
for ($k = 0; $k < 5; $k++) {
    $o->{'k' . ($k % 2)} = $k;
    $o->v = ($o->v ?? 0) + $k;
    $o->{'12'} = $k;
}
var_dump((array)$o);

// ---- calls bound at compile time
class A
{
    public function run(): string
    {
        return $this->priv() . $this->fin() . $this->only() . $this->over();
    }

    private function priv(): string
    {
        return 'A.priv ';
    }

    final public function fin(): string
    {
        return 'A.fin ';
    }

    public function only(): string
    {
        return 'A.only ';
    }

    public function over(): string
    {
        return 'A.over ';
    }

    public function peer(?A $other): string
    {
        return $other?->priv() ?? 'null ';
    }

    public function call(A $x): string
    {
        return $x->only() . $x->over();
    }

    public static function make(): string
    {
        return static::label();
    }

    public static function label(): string
    {
        return 'A';
    }
}

class B extends A
{
    private function priv(): string
    {
        return 'B.priv ';
    }

    public function over(): string
    {
        return 'B.over ';
    }

    public static function label(): string
    {
        return 'B';
    }
}

final class C extends A
{
}

foreach ([new A(), new B(), new C(), new A()] as $x) {
    echo get_class($x), ': ', $x->run(), $x->peer($x), $x->call($x), A::make(), B::make(), C::make(), $x::make(), "\n";
}
try {
    (new A())->call(...[null]);
} catch (TypeError $e) {
    echo "TypeError\n";
}

final class P
{
    public function __construct(public int $x = 0, public ?P $next = null)
    {
    }

    public function sum(?P $p): int
    {
        return $p === null ? 0 : $p->x + $this->sum($p->next);
    }

    public function x(?P $p): ?int
    {
        return $p?->x;
    }
}

$chain = new P(1, new P(2, new P(3)));
echo $chain->sum($chain), ' ', var_export($chain->x(null), true), "\n";

class G
{
    public int $n = 1;

    public function get(G $g): int
    {
        return $g->n + $g->twice();
    }

    public function twice(): int
    {
        return $this->n * 2;
    }
}

eval('class H extends G { public int $n = 10; public function twice(): int { return -1; } }');
$g = new G();
$h = new H();
echo $g->get($g), ' ', $g->get($h), ' ', $h->get($h), "\n";

// a parameter rebound by name: no compile-time binding
function rebind(G $g): int
{
    $name = 'g';
    $$name = new class extends G {
        public function twice(): int
        {
            return 100;
        }
    };
    return $g->twice();
}
echo rebind(new G()), "\n";

// ---- closures from methods rebound to other objects
class Q
{
    public $y = 'Q.y';

    public function f(): Closure
    {
        return function () {
            return $this->y;
        };
    }
}

class R
{
    public $z = 0;
    public $y = 'R.y';
}

$f = (new Q())->f();
echo $f(), ' ', Closure::bind($f, new R(), R::class)(), ' ', $f->call(new R()), "\n";
$arrow = Closure::bind(fn () => $this->y, new R(), R::class);
echo $arrow(), "\n";
$outer = Closure::bind(function () {
    return (fn ($k) => $this->y . $k)('!');
}, new Q(), Q::class);
echo $outer(), "\n";

// ---- magic name strings stay intact
class Bag
{
    private array $d = [];

    public function __get($n)
    {
        $n .= '?';
        return $n . ($this->d[substr($n, 0, -1)] ?? '-');
    }

    public function __set($n, $v)
    {
        $this->d[$n] = $v;
    }
}

$b = new Bag();
for ($k = 0; $k < 3; $k++) {
    $b->alpha = $k;
    echo $b->alpha, ' ', $b->beta, ' ';
}
echo "\n";

// ---- a receiver held in a class-typed property
final class Leaf
{
    public function __construct(public ?Leaf $next = null, public int $v = 1)
    {
    }

    public function total(): int
    {
        return $this->v + ($this->next === null ? 0 : $this->next->total());
    }

    public function broken(): int
    {
        return $this->next->total();
    }
}

$l = new Leaf(new Leaf(new Leaf(null, 3), 2));
echo $l->total(), "\n";
try {
    (new Leaf())->broken();
} catch (Error $e) {
    echo $e->getMessage(), "\n";
}
