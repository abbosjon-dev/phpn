<?php
// object ids (#N) depend on GC in PHP, so they are not compared
function ob_dump($o) { var_dump((array)$o); }
class Point
{
    public const ORIGIN = 'center';
    public static int $count = 0;

    public function __construct(public float $x = 0, public float $y = 0)
    {
        self::$count++;
        static::$count += 0;
    }

    public function distance(Point $b): float
    {
        return sqrt(($this->x - $b->x) ** 2 + ($this->y - $b->y) ** 2);
    }

    public function move(float $dx, float $dy): static
    {
        $this->x += $dx;
        $this->y += $dy;
        return $this;
    }

    public function __toString(): string
    {
        return "($this->x, {$this->y})";
    }

    public static function zero(): self
    {
        return new self();
    }
}

$a = new Point(3, 4);
$b = Point::zero();
echo $a, " ", $b, " ", $a->distance($b), " ", Point::ORIGIN, " ", Point::$count, "\n";
echo $a->move(1, 1)->move(-4, -5), "\n";
$c = $a;          // objects are passed by handle
$c->x = 100;
echo $a->x, "\n";
$d = clone $a;
$d->x = 1;
echo $a->x, " ", $d->x, "\n";
var_dump($a instanceof Point, $a == $d, $a === $c, $a == clone $a);

abstract class Shape
{
    protected static array $registry = [];
    abstract public function area(): float;

    public function __construct(protected string $name)
    {
        static::$registry[] = $name;
    }

    public function describe(): string
    {
        return sprintf("%s: %.2f", $this->name, $this->area());
    }

    public static function registry(): array { return self::$registry; }

    public static function create(...$args): static { return new static(...$args); }
}

interface Colored { const DEFAULT = 'black'; public function color(): string; }

class Circle extends Shape implements Colored
{
    public function __construct(private float $r)
    {
        parent::__construct('circle');
    }

    public function area(): float { return M_PI * $this->r ** 2; }
    public function color(): string { return self::DEFAULT; }
}

final class Rectangle extends Shape
{
    public function __construct(private float $w, private float $h, private string $color = 'green')
    {
        parent::__construct($w == $h ? 'square' : 'rectangle');
    }

    public function area(): float { return $this->w * $this->h; }

    public function describe(): string
    {
        return strtoupper(parent::describe()) . " [$this->color]";
    }
}

$shapes = [new Circle(1), new Rectangle(2, 3), new Rectangle(2, 2, 'red')];
foreach ($shapes as $s) {
    echo $s->describe(), "\n";
}
usort($shapes, fn(Shape $a, Shape $b) => $a->area() <=> $b->area());
echo implode(", ", array_map(fn($s) => get_class($s), $shapes)), "\n";
echo implode(",", Shape::registry()), "\n";
var_dump($shapes[0] instanceof Colored, $shapes[1] instanceof Colored, $shapes[1] instanceof Shape, Circle::DEFAULT);
echo get_parent_class($shapes[0]), " ", Circle::class, " ", $shapes[0]::class, "\n";
var_dump(method_exists('Circle', 'area'), property_exists('Rectangle', 'w'), class_exists('Circle'), interface_exists('Colored'));

class Counter implements Countable
{
    private array $items = [];
    private static ?Counter $instance = null;
    public static function get(): static { return self::$instance ??= new static(); }
    public function add(string $k): static { $this->items[$k] = ($this->items[$k] ?? 0) + 1; return $this; }
    public function count(): int { return count($this->items); }
    public function top(): array { arsort($this->items); return array_slice($this->items, 0, 2, true); }
}
Counter::get()->add('a')->add('b')->add('a');
Counter::get()->add('c')->add('a');
echo count(Counter::get()), " ", json_encode(Counter::get()->top()), " ", Counter::get() === Counter::get() ? 'singleton' : 'no', "\n";

class Base { public $a = 1; protected $b = 2; private $c = 3; public ?int $kind; public function getC() { return $this->c; } }
class Child extends Base { private $c = 'child'; public $d = [1, 2]; public function childC() { return $this->c; } }
$o = new Child;
print_r($o);
ob_dump($o);
print_r($o);
echo "\n", $o->getC(), " ", $o->childC(), "\n";
var_dump(get_object_vars($o));
echo json_encode($o), "\n";
foreach ($o as $k => $v) echo "$k=", json_encode($v), " ";
echo "\n";
$std = new stdClass;
$std->name = 'Ali';
$std->age = 30;
$std->tags[] = 'php';
echo json_encode($std), " ", $std->name, " ", isset($std->age) ? 'yes' : 'no', " ", isset($std->address) ? 'yes' : 'no', "\n";
unset($std->age);
ob_dump($std);

class Config
{
    private array $data = [];
    public function __get($name) { return $this->data[$name] ?? "missing:$name"; }
    public function __set($name, $value) { $this->data[$name] = $value; }
    public function __call($name, $args) { return "$name(" . implode(",", $args) . ")"; }
    public static function __callStatic($name, $args) { return "static $name"; }
}
$k = new Config;
echo $k->foo(1, 2), " ", Config::bar(), "\n";

class Fluent
{
    private array $parts = [];
    public function __invoke($x) { return $x * 2; }
    public function add(string $p): self { $this->parts[] = $p; return $this; }
    public function build(): string { return implode(' ', $this->parts); }
}
$f = new Fluent;
echo $f(21), " ", (new Fluent)->add('hello')->add('world')->build(), " ", implode(",", array_map(new Fluent, [1, 2])), "\n";
echo implode(",", array_map([new Fluent, '__invoke'], [5])), " ", call_user_func([Point::class, 'zero']), " ", call_user_func('Point::zero'), "\n";

class Money
{
    public function __construct(public readonly int $amount, public readonly string $currency = 'UZS') {}
    public function add(Money $b): static { return new static($this->amount + $b->amount, $this->currency); }
    public function withAmount(int $m): static { return new static($m, $this->currency); }
}
$p = (new Money(1000))->add(new Money(500));
echo $p->amount, " ", $p->currency, " ", $p->withAmount(5)->amount, "\n";

class Inner
{
    private int $n = 0;
    public function counter(): Closure
    {
        return function () { return ++$this->n; };
    }
    public function mapper(): array
    {
        return array_map(fn($x) => $x * $this->n, [1, 2, 3]);
    }
    public static function create(): static { return new static; }
}
$i = Inner::create();
$cnt = $i->counter();
$cnt(); $cnt();
echo $cnt(), " ", implode(",", $i->mapper()), "\n";
echo __LINE__, " ", basename(__FILE__), "\n";
class Meta { public function info() { return __CLASS__ . "|" . __FUNCTION__ . "|" . __METHOD__; } }
echo (new Meta)->info(), "\n";

