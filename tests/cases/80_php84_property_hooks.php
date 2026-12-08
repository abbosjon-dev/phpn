<?php
// PHP 8.4 property hooks: get/set hooks, virtual properties, short forms, interface and abstract properties,
// parent::$prop::get(), how var_dump/get_object_vars/foreach/json_encode/var_export/(array)/serialize see them.
// Expected output: produced with PHP 8.6.

// the objects var_dump() shows are made first (their #ids then match PHP's)
$dumps = [new Temp(), new Test(), new TestChild()];

interface Named
{
    public string $name { get; }
}

interface HasId
{
    public int $id { get; set; }
}

abstract class Shape implements Named
{
    abstract public float $area { get; }
    public string $name {
        get => static::class;
    }
}

class Square extends Shape
{
    public function __construct(private float $side) {}
    public float $area {
        get => $this->side ** 2;
    }
}

$s = new Square(3);
echo $s->name, ' ', $s->area, "\n";
var_dump($s instanceof Named);

class User
{
    public string $name {
        get => ucfirst($this->name);
        set(string $v) {
            $this->name = trim($v);
        }
    }
    public string $full {
        get => $this->name . ' ' . $this->last;
    }
    public function __construct(public string $last = 'x') {}
}

$u = new User('smith');
$u->name = '  bob ';
echo $u->name, "\n";
echo $u->full, "\n";
var_dump($u);
print_r(get_object_vars($u));
echo json_encode($u), "\n";
try {
    $u->full = 'x';
} catch (Error $e) {
    echo $e->getMessage(), "\n";
}
var_dump(isset($u->full), isset($u->nope));
try {
    unset($u->name);
} catch (Error $e) {
    echo $e->getMessage(), "\n";
}

// a child class's hooks wrap the parent's
class Base
{
    public int $x = 1 {
        get {
            echo "Base get\n";
            return $this->x;
        }
        set {
            echo "Base set $value\n";
            $this->x = $value;
        }
    }
}

class Child extends Base
{
    public int $x {
        get {
            echo "Child get\n";
            return parent::$x::get() * 10;
        }
        set {
            echo "Child set\n";
            parent::$x::set($value + 1);
        }
    }
}

$c = new Child();
$c->x = 5;
echo $c->x, "\n";
$c->x += 2;
echo $c->x, "\n";

class Rec implements HasId
{
    private array $log = [];
    public int $id {
        set(int $v) {
            $this->log[] = __FUNCTION__ . ":$v";
            $this->id = $v;
        }
    }
    public function log(): string
    {
        return implode(',', $this->log);
    }
}

$r = new Rec();
$r->id = 3;
$r->id++;
echo $r->id, ' ', $r->log(), "\n";

class Temp
{
    public float $c = 0.0;
    public float $f {
        get => $this->c * 9 / 5 + 32;
        set => $this->c = ($value - 32) * 5 / 9;
    }
    public array $list {
        get => [1, 2, 3];
    }
}

$t = $dumps[0];
$t->f = 212;
echo $t->c, ' ', $t->f, "\n";
try {
    $t->list[] = 4;
} catch (Error $e) {
    echo get_class($e), ': ', $e->getMessage(), "\n";
}
var_dump($t);
foreach ($t as $k => $v) {
    echo $k, '=', json_encode($v), "\n";
}
var_export($t);
echo "\n";
print_r((array)$t);
echo serialize($t), "\n";
var_dump(isset($t->f), isset($t->list[1]), empty($t->list));
print_r(get_class_methods($t));
var_dump(method_exists($t, '$f::get'));

// lazy initialization through the backing value
class Lazy
{
    public ?string $v = null {
        get => $this->v ??= strtoupper('computed');
    }
}

$l = new Lazy();
echo $l->v, "\n";

class SetOnly
{
    public string $w {
        set {
            echo "set $value\n";
        }
    }
}

$so = new SetOnly();
$so->w = 'a';
try {
    echo $so->w;
} catch (Error $e) {
    echo $e->getMessage(), "\n";
}

// an object held by a get-only property can still be changed through it
class Holder
{
    private ArrayObject $store;
    public ArrayObject $items {
        get => $this->store;
    }
    public function __construct()
    {
        $this->store = new ArrayObject();
    }
}

$h = new Holder();
$h->items[] = 'one';
$h->items->append('two');
echo count($h->items), "\n";

// dumping
class Test
{
    public $addedHooks = 'addedHooks';
    public $virtual {
        get {
            return strtoupper('virtual');
        }
    }
    public $backed = 'backed' {
        get {
            return strtoupper($this->backed);
        }
        set {
            $this->backed = $value;
        }
    }
    public $writeOnly {
        set {}
    }
    private $private = 'private' {
        get {
            return strtoupper($this->private);
        }
        set {
            $this->private = $value;
        }
    }
    private $changed = 'changed Test' {
        get {
            return strtoupper($this->changed);
        }
    }
    public function dumpTest()
    {
        var_dump(get_object_vars($this));
        var_export($this);
        echo "\n";
    }
}

class TestChild extends Test
{
    public $addedHooks = 'addedHooks' {
        get {
            return strtoupper(parent::$addedHooks::get());
        }
    }
    private $changed = 'changed Child' {
        get {
            return strtoupper($this->changed);
        }
    }
}

foreach ([$dumps[1], $dumps[2]] as $o) {
    var_dump($o);
    var_dump(get_object_vars($o));
    var_export($o);
    echo "\n";
    echo json_encode($o), "\n";
}
(new TestChild())->dumpTest();
