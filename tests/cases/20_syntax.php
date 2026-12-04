<?php
// ===== references =====
$a = 1;
$b = &$a;
$b = 5;
echo "$a $b\n";
$b++;
$a .= "!";
echo "$a $b\n";

function swap(&$x, &$y) { [$x, $y] = [$y, $x]; }
$p = 'first'; $q = 'second';
swap($p, $q);
echo "$p $q\n";

$numbers = [1, 2, 3, 4];
foreach ($numbers as $i => &$v) {
    $v = $v * 10 + $i;
}
unset($v);
echo implode(",", $numbers), "\n";
$m = ['a' => ['x' => 1], 'b' => ['x' => 2]];
foreach ($m as $k => &$row) { $row['y'] = strtoupper($k); }
unset($row);
echo json_encode($m), "\n";

$total = 0;
$add = function (int $n) use (&$total) { $total += $n; return $total; };
$add(5); $add(10);
echo "total=$total\n";
$log = [];
$write = function ($s) use (&$log) { $log[] = $s; };
$write('a'); $write('b');
echo implode('|', $log), "\n";

function counter() { $c = 0; return [function () use (&$c) { return ++$c; }, function () use (&$c) { return $c; }]; }
[$inc, $get] = counter();
$inc(); $inc(); $inc();
echo "counter=", $get(), "\n";

class Stack
{
    private array $items = [];
    public function popInto(&$out): bool { if (!$this->items) return false; $out = array_pop($this->items); return true; }
    public function push(...$x): static { foreach ($x as $i) $this->items[] = $i; return $this; }
    public static function normalize(array &$arr, callable $f): void { foreach ($arr as &$x) $x = $f($x); }
}
$st = (new Stack)->push(1, 2, 3);
while ($st->popInto($val)) echo "pop=$val ";
echo "\n";
$data = [' a ', ' b'];
Stack::normalize($data, 'trim');
echo json_encode($data), "\n";
$obj = new stdClass; $obj->n = 1;
$r = &$obj->n;
$r = 99;
echo $obj->n, "\n";
$mod = function (array &$arr) { $arr[] = 'new'; };
$list = ['old'];
$mod($list);
echo implode(',', $list), "\n";

// ===== named arguments =====
function make(string $name, int $age = 18, string $city = 'Tashkent', bool $active = true): string
{
    return "$name/$age/$city/" . ($active ? 'active' : 'inactive');
}
echo make('Ali'), " | ", make(name: 'Vali', city: 'Samarkand'), " | ", make('Gul', active: false), " | ", make(age: 30, name: 'Bek'), "\n";
final class Point
{
    public function __construct(public float $x = 0, public float $y = 0, public string $label = 'P') {}
    public function move(float $dx = 0, float $dy = 0): static { return new static($this->x + $dx, $this->y + $dy, $this->label); }
    public static function of(float $x = 0, float $y = 0): self { return new self(y: $y, x: $x); }
}
$n = new Point(y: 5, label: 'A');
echo json_encode($n), " ", json_encode($n->move(dy: 2)), " ", json_encode(Point::of(y: 7)), "\n";

// ===== anonymous classes =====
interface Greeter { public function hello(): string; }
$s = new class('World') implements Greeter {
    public function __construct(private string $who) {}
    public function hello(): string { return "Hello, {$this->who}!"; }
};
echo $s->hello(), " ", $s instanceof Greeter ? 'Greeter' : '', " ", explode("\0", get_class($s))[0], "\n";
abstract class Animal { abstract public function sound(): string; public function speak(): string { return static::class === self::class ? '' : $this->sound(); } }
$animals = [new class extends Animal { public function sound(): string { return 'Meow'; } }, new class extends Animal { public function sound(): string { return 'Woof'; } }];
echo implode(' ', array_map(fn($h) => $h->sound() . '/' . explode("\0", get_class($h))[0], $animals)), "\n";

// ===== first-class callable =====
$len = strlen(...);
$upper = strtoupper(...);
echo $len('hello'), " ", $upper('abc'), " ", implode(',', array_map(trim(...), [' x ', ' y'])), "\n";
class Multiplier { public function __construct(private int $k) {} public function times(int $x): int { return $x * $this->k; } public static function twice(int $x): int { return $x * 2; } }
$h = new Multiplier(3);
$f = $h->times(...);
$g = Multiplier::twice(...);
$c = Closure::fromCallable('strrev');
echo $f(5), " ", $g(5), " ", implode(',', array_map($h->times(...), [1, 2])), " ", $c('abc'), "\n";
$fn = fn($x) => $x + 1;
$fn2 = $fn(...);
echo $fn2(41), "\n";

// ===== ArrayAccess =====
class Config implements ArrayAccess, Countable
{
    private array $d = [];
    public function offsetExists(mixed $k): bool { return isset($this->d[$k]); }
    public function offsetGet(mixed $k): mixed { return $this->d[$k] ?? "missing"; }
    public function offsetSet(mixed $k, mixed $v): void { if ($k === null) $this->d[] = $v; else $this->d[$k] = $v; }
    public function offsetUnset(mixed $k): void { unset($this->d[$k]); }
    public function count(): int { return count($this->d); }
}
$k = new Config;
$k['db'] = 'sqlite';
$k['port'] = 8080;
$k[] = 'first';
$k[] = 'second';
echo $k['db'], " ", $k['port'], " ", $k[0], " ", $k['missing'], " ", count($k), "\n";
var_dump(isset($k['db']), isset($k['nope']), empty($k['port']), $k['db'] ?? 'def', $k['zzz'] ?? 'def');
unset($k['db']);
var_dump(isset($k['db']), count($k));
