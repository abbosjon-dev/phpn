<?php
class Config
{
    private array $data = ['present' => 1];
    private $hidden = 'secret';
    public function __get($name) { echo "[get $name]"; return $this->data[$name] ?? null; }
    public function __set($name, $value) { echo "[set $name]"; $this->data[$name] = $value; }
    public function __isset($name) { return isset($this->data[$name]); }
    public function __unset($name) { echo "[unset $name]"; unset($this->data[$name]); }
}
$k = new Config;
$k->color = 'red';
echo $k->color, " ", $k->present, " ", var_export($k->missing, true), " ", $k->hidden, "\n";
var_dump(isset($k->color), isset($k->missing), empty($k->present));
unset($k->color);
var_dump(isset($k->color));

class Base
{
    private $p = 'base-private';
    protected $q = 'base-protected';
    public static function create(): static { return new static(); }
    public static function name(): string { return static::class . '/' . self::class . '/' . get_called_class(); }
    public function hello() { return 'Base:' . $this->inner(); }
    private function inner() { return 'base-inner'; }
    public function p() { return $this->p; }
}
class Child extends Base
{
    private $p = 'child-private';
    public function inner() { return 'child-inner'; }
    public function q() { return $this->q; }
}
$b = Child::create();
echo get_class($b), " ", Child::name(), " ", Base::name(), " ", $b->hello(), " ", $b->p(), " ", $b->q(), "\n";

$errors = [
    fn() => (new Base)->p,
    fn() => (new Child)->q,
    function () { $k = new Config; return $k->data2 = 5; },
    fn() => (new class_test)->x,
];
class class_test { public int $x; public readonly int $ro; public function __construct() { } public function setRo() { $this->ro = 1; $this->ro = 2; } }
foreach ($errors as $i => $f) {
    try { $r = $f(); echo "$i: ok ", json_encode($r), "\n"; }
    catch (Error $e) { echo "$i: ", get_class($e), ": ", $e->getMessage(), "\n"; }
}
try { (new class_test)->setRo(); } catch (Error $e) { echo $e->getMessage(), "\n"; }
// the message changed in PHP 8.4 (readonly implies protected(set)): tested in 80_php84_asymmetric_visibility
try { $t = new class_test; $t->ro = 5; } catch (Error $e) { echo get_class($e), "\n"; }
try { (new Base)->inner(); } catch (Error $e) { echo $e->getMessage(), "\n"; }
try { $c = "Child"; $c::missing(); } catch (Error $e) { echo $e->getMessage(), "\n"; }
try { $s = 'Shape2'; abstract class Shape2 {} new $s; } catch (Error $e) { echo $e->getMessage(), "\n"; }

class ItemList implements IteratorAggregate, Countable, JsonSerializable
{
    private array $items = [];
    public function add($x): static { $this->items[] = $x; return $this; }
    public function getIterator(): Iterator { return new ListIterator2($this->items); }
    public function count(): int { return count($this->items); }
    public function jsonSerialize(): mixed { return ['items' => $this->items, 'n' => count($this)]; }
}
class ListIterator2 implements Iterator
{
    private int $i = 0;
    public function __construct(private array $a) {}
    public function current(): mixed { return strtoupper($this->a[$this->i]); }
    public function key(): mixed { return "k{$this->i}"; }
    public function next(): void { $this->i++; }
    public function rewind(): void { $this->i = 0; }
    public function valid(): bool { return $this->i < count($this->a); }
}
$r = (new ItemList)->add('a')->add('b')->add('c');
foreach ($r as $k => $v) echo "$k=$v ";
echo count($r), " ", json_encode($r), "\n";

class Squares implements Iterator
{
    private $n = 0;
    public function __construct(private int $max) {}
    public function current(): mixed { return $this->n * $this->n; }
    public function key(): mixed { return $this->n; }
    public function next(): void { $this->n++; }
    public function rewind(): void { $this->n = 1; }
    public function valid(): bool { return $this->n <= $this->max; }
}
foreach (new Squares(5) as $k => $v) { if ($k == 4) break; echo "$k:$v "; }
echo "\n";

abstract class Model
{
    protected static array $registry = [];
    protected array $attrs = [];
    abstract protected static function table(): string;
    public static function make(array $attrs): static
    {
        $m = new static();
        foreach ($attrs as $k => $v) $m->attrs[$k] = $v;
        static::$registry[static::table()][] = $m;
        return $m;
    }
    public function __get($k) { return $this->attrs[$k] ?? null; }
    public static function count(): int { return count(static::$registry[static::table()] ?? []); }
    public function toArray(): array { return ['_table' => static::table()] + $this->attrs; }
}
class User extends Model { protected static function table(): string { return 'users'; } }
class Post extends Model { protected static function table(): string { return 'posts'; } }
User::make(['name' => 'Ali']);
User::make(['name' => 'Vali']);
$p = Post::make(['title' => 'Hello']);
echo User::count(), " ", Post::count(), " ", $p->title, " ", json_encode($p->toArray()), "\n";

interface Shape { public function area(): float; }
interface Named { public function name(): string; }
final class Sq implements Shape, Named
{
    public function __construct(private readonly float $s) {}
    public function area(): float { return $this->s ** 2; }
    public function name(): string { return 'sq'; }
}
function describe(Shape&Named $x): string { return $x->name() . '=' . $x->area(); }
echo describe(new Sq(3)), " ", implode(",", class_implements_list(new Sq(1))), "\n";
function class_implements_list($o) { $r = []; foreach (['Shape', 'Named', 'Countable'] as $i) if ($o instanceof $i) $r[] = $i; return $r; }

class Node { public ?Node $next = null; public function __construct(public int $val) {} }
$head = null;
for ($i = 5; $i >= 1; $i--) { $n = new Node($i); $n->next = $head; $head = $n; }
$s = [];
for ($c = $head; $c !== null; $c = $c->next) $s[] = $c->val;
echo implode("->", $s), " ", $head?->next?->next?->val, " ", var_export($head->next->next->next->next->next?->val, true), "\n";

class Temp { public $v = 1; public function __clone() { $this->v = 'clone'; } }
$t1 = new Temp; $t2 = clone $t1;
echo $t1->v, " ", $t2->v, "\n";
$arr = ['o' => new Temp];
$arr2 = $arr;
$arr2['o']->v = 'shared';
echo $arr['o']->v, "\n";
$o = (object)['name' => 'Ali', 'age' => 30];
print_r($o); var_dump($o->name); print_r((object)null); print_r((object)'x'); var_dump((array)(object)['a' => 1]);
$o->fresh = true;
foreach ($o as $k => $v) echo "$k=", var_export($v, true), "\n";
echo json_encode($o), "\n";
