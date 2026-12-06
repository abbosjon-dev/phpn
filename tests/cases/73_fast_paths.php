<?php
// Fast paths of the compiler/runtime that must behave exactly like the generic code: constant string array keys,
// polymorphic inline caches for methods and properties, object type checks, ===, integer sorts, array_unique.

// ---- constant string keys
$a = ['name' => 'x', 'qty' => 3, '12' => 'twelve', 'null' => null, '' => 'empty', '1.5' => 'f', '-0' => 'm0'];
var_dump($a['name'], $a['qty'], $a[12], $a['12'], $a[''], $a['1.5'], $a['-0'], isset($a['null']), isset($a['name']),
    $a['null'] ?? 'dflt', $a['missing'] ?? 'dflt', array_key_exists('null', $a));
$packed = [10, 20, 30];
var_dump($packed['0'], isset($packed['1']), $packed['x'] ?? 'none');
$b = $a;                 // copy-on-write: the write below must not change $a
$b['name'] = 'changed';
$b['new'] = 1;
$b['qty']++;
$b['qty'] += 10;
echo $a['name'], ' ', $b['name'], ' ', $a['qty'], ' ', $b['qty'], ' ', count($a), ' ', count($b), "\n";
$n = null;
$n['k'] = 'auto';        // null becomes an array
var_dump($n);
$s = 'hello';
var_dump($s['0'] ?? 'q', isset($s['x']));
try {
    echo $s['name'];
} catch (\TypeError $e) {
    echo get_class($e), ': ', $e->getMessage(), "\n";
}
echo @$a['nope'] === null ? "null\n" : "set\n";
class Bag implements ArrayAccess
{
    private array $d = [];
    public function offsetExists(mixed $o): bool { echo "exists($o) "; return isset($this->d[$o]); }
    public function offsetGet(mixed $o): mixed { echo "get($o) "; return $this->d[$o] ?? null; }
    public function offsetSet(mixed $o, mixed $v): void { echo "set($o) "; $this->d[$o] = $v; }
    public function offsetUnset(mixed $o): void { unset($this->d[$o]); }
}
$bag = new Bag();
$bag['color'] = 'red';
echo $bag['color'], ' ', isset($bag['color']) ? 'y' : 'n', ' ', $bag['size'] ?? 'none', "\n";
$rows = [];
for ($i = 0; $i < 50; $i++) {
    $rows[] = ['id' => $i, 'tag' => $i % 3 ? 'a' : 'b'];
}
$byTag = [];
foreach ($rows as $r) {
    $byTag[$r['tag']]['count'] = ($byTag[$r['tag']]['count'] ?? 0) + 1;
    $byTag[$r['tag']]['ids'][] = $r['id'];
}
echo json_encode($byTag), "\n";
$keys = [];
for ($i = 0; $i < 300; $i++) {
    $keys['key' . $i] = $i;
}
unset($keys['key5'], $keys['key100']);
echo $keys['key299'], ' ', $keys['key6'], ' ', isset($keys['key5']) ? 'y' : 'n', ' ', count($keys), "\n";

// ---- polymorphic call sites (more classes than cache entries), statics, __call, private precedence
interface Animal { public function speak(): string; }
abstract class Base implements Animal
{
    public string $kind = 'base';
    public function describe(): string { return static::class . ':' . $this->speak() . ':' . $this->secret(); }
    private function secret(): string { return 'base-secret'; }
    public static function make(): static { return new static(); }
}
class Dog extends Base { public string $kind = 'dog'; public function speak(): string { return 'woof'; } }
class Cat extends Base { public function speak(): string { return 'meow'; } private function secret(): string { return 'cat-secret'; } }
class Cow extends Base { public string $kind = 'cow'; public function speak(): string { return 'moo'; } }
class Owl extends Base { public function speak(): string { return 'hoot'; } }
class Fox extends Base { public string $kind = 'fox'; public function speak(): string { return '???'; } public static function stat(): string { return 'static-fox'; } }
final class Ghost { public function __call($n, $a) { return "ghost-$n(" . implode(',', $a) . ')'; } public $kind = 'ghost'; }
$zoo = [new Dog(), new Cat(), new Cow(), new Owl(), new Fox(), new Ghost(), Dog::make(), Fox::make()];
$out = [];
for ($round = 0; $round < 3; $round++) {
    foreach ($zoo as $z) {
        $out[] = $z->speak() . '/' . $z->kind;
    }
    foreach ($zoo as $z) {
        if ($z instanceof Base) {
            $out[] = $z->describe();
        }
    }
}
echo implode(' ', array_slice($out, 0, 16)), "\n", md5(implode(' ', $out)), "\n";
$f = new Fox();
echo $f->stat(), ' ', $zoo[5]->stat(1, 2), "\n";
try {
    $nothing = null;
    $nothing->speak();
} catch (\Error $e) {
    echo $e->getMessage(), "\n";
}
abstract class Shape { abstract public function area(): float; public function twice(): float { return 2 * $this->area(); } }
class Sq extends Shape { public function __construct(public float $s = 2) {} public function area(): float { return $this->s ** 2; } }
echo (new Sq())->twice(), "\n";

// ---- object parameter and return types (exact class, parent, interface, nullable, static)
function feed(Animal $a): string { return $a->speak(); }
function pick(?Base $b): ?Base { return $b; }
function exact(Dog $d): Dog { return $d; }
$t = '';
for ($i = 0; $i < 20; $i++) {
    $t .= feed($zoo[$i % 5]) . (pick($i % 2 ? null : $zoo[$i % 5]) === null ? 'N' : 'B') . exact($zoo[0])->speak();
}
echo md5($t), "\n";
foreach ([fn () => feed(new Ghost()), fn () => exact(new Cat()), fn () => pick(new Ghost())] as $bad) {
    try {
        $bad();
    } catch (\TypeError $e) {
        echo preg_replace('/, called in .*/', '', $e->getMessage()), "\n";
    }
}
class Prop { public ?int $n = null; public int $typed; }
$objs = [new Prop(), new Prop()];
$objs[0]->n = 5;
foreach ($objs as $o) {
    echo var_export($o->n, true), ' ';
    try {
        echo $o->typed;
    } catch (\Error $e) {
        echo $e->getMessage(), "\n";
    }
}

// ---- === on every type pair
$vals = [null, false, true, 0, 1, -1, 0.0, -0.0, 1.0, NAN, '', '0', '1', 'a', [], [1], [1.0], new stdClass()];
$m = '';
foreach ($vals as $x) {
    foreach ($vals as $y) {
        $m .= $x === $y ? '1' : '0';
    }
}
echo $m, "\n";

// ---- sorts of int arrays (inlined comparison) and of everything else
mt_srand(7);
$ints = [];
for ($i = 0; $i < 1000; $i++) {
    $ints['k' . $i] = mt_rand(-50, 50);
}
$x = $ints; sort($x); echo md5(json_encode($x)), ' ';
$x = $ints; rsort($x); echo md5(json_encode($x)), ' ';
$x = $ints; asort($x); echo md5(json_encode($x)), ' ';
$x = $ints; arsort($x); echo md5(json_encode($x)), "\n";
$byInt = array_flip(range(0, 999));
shuffle($byInt);
$x = array_flip($byInt); ksort($x); echo md5(json_encode($x)), ' ';
krsort($x); echo md5(json_encode($x)), "\n";
$mixed = [3, 1.5, '2', 10, '10', -1, 2, true, null, 'abc', 0];
$x = $mixed; sort($x); var_export($x); echo "\n";
$x = [5, 3, 5, 1, 3]; asort($x); var_export($x); echo "\n";
$x = [PHP_INT_MAX, PHP_INT_MIN, 0, -1, 1]; sort($x); echo implode(',', $x), "\n";
$x = [3, 1, 2]; sort($x, SORT_STRING); echo implode(',', $x), ' ';
$x = [10, 9, 100]; sort($x, SORT_STRING); echo implode(',', $x), ' ';
$x = [10, 9, 100]; rsort($x); echo implode(',', $x), "\n";
$sorted = range(1, 100); sort($sorted); echo $sorted[0], $sorted[99], ' ';
$rev = range(100, 1); sort($rev); echo $rev[0], $rev[99], "\n";

// ---- array_unique with ints, numeric strings and floats
var_export(array_unique([1, '1', 2, '02', 2.0, -3, '-3', 0, '0', '', null, false, 9223372036854775807, '9223372036854775807', 'a', 'A']));
echo "\n";
