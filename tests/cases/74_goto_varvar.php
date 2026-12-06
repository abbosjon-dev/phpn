<?php
// goto, $$name, ReflectionFunction, WeakMap, [...$traversable], Foo::{'name'}(), (expr)(...),
// first-class callables of by-reference built-ins

function find(array $items, string $want): string
{
    foreach ($items as $i => $it) {
        foreach ($it as $x) {
            if ($x === $want) {
                goto found;
            }
        }
    }
    return "none";
    found:
    return "found at $i";
}
echo find([[1, 'a'], ['b', 'c']], 'c'), "\n";
echo find([[1, 'a']], 'z'), "\n";

function retry(): int
{
    $n = 0;
    again:
    $n++;
    try {
        if ($n < 3) {
            throw new Exception("try $n");
        }
    } catch (Exception $e) {
        echo $e->getMessage(), "\n";
        goto again;
    }
    return $n;
}
echo retry(), "\n";

class T
{
    public function m(int $k): string
    {
        try {
            if ($k > 1) {
                goto big;
            }
        } catch (Error $e) {
        }
        return "small";
        big:
        try {
            throw new RuntimeException("after jump");
        } catch (RuntimeException $e) {
            return $e->getMessage();
        }
    }
}
$t = new T();
echo $t->m(1), ' ', $t->m(5), "\n";
$f = function () {
    $i = 0;
    loop:
    if (++$i < 4) {
        goto loop;
    }
    return $i;
};
echo $f(), "\n";

function pick(string $unit, int $years = 1, int $months = 2, int $days = 3): int
{
    return $$unit;
}
var_dump(pick('months'), pick('days', 0, 0, 9));

function fill(array $keys): array
{
    $a = null;
    $b = null;
    foreach ($keys as $i => $k) {
        $$k = $i * 10;
    }
    $name = 'b';
    ${$name} .= '!';
    return [$a, $b];
}
var_dump(fill(['a', 'b']));

function check(?int $year = null, ?int $month = null): string
{
    foreach (['year' => [0, 9999], 'month' => [1, 12]] as $field => $range) {
        if ($$field !== null && (!\is_int($$field) || $$field < $range[0] || $$field > $range[1])) {
            return "bad $field " . $$field;
        }
    }
    return 'ok';
}
var_dump(check(2020, 5), check(2020, 13));

function byRef(): array
{
    $list = [1, 2, 3];
    $variable = 'list';
    foreach ($$variable as $i => &$v) {
        $v *= 2;
    }
    unset($v);
    $x = 'list';
    $$x[] = 99;
    return $list;
}
var_dump(byRef());
$g = 5;
$n = 'g';
var_dump($$n);
$s = 'gg';
$$s = 'dyn';

class K {}
$m = new WeakMap();
$a = new K();
$b = new K();
$m[$a] = 1;
$m[$b] = ['x'];
var_dump(count($m), isset($m[$a]), $m[$b]);
unset($m[$b]);
foreach ($m as $k => $v) {
    var_dump($k === $a, $v);
}
try {
    $m[$b];
} catch (Error $e) {
    echo get_class($e), "\n";
}
$r = WeakReference::create($a);
var_dump($r->get() === $a);
function gen() { yield 1 => 'a'; yield 2 => 'b'; }
var_dump([...gen()], [0, ...new ArrayIterator(['x' => 1, 'y' => 2])]);
function sum(...$n) { return array_sum($n); }
var_dump(sum(...new ArrayIterator([1, 2, 3])));
class Cls { public static function hello($x) { return "hi $x"; } public static function make() { return static::{'hel' . 'lo'}('there'); } }
var_dump(Cls::make(), Cls::{'hello'}(5));

function f(int $a, &$b, ...$rest) { return $a; }
$c = fn ($x, $y = 2) => $x;
$r = new ReflectionFunction($c);
var_dump($r->getNumberOfParameters(), $r->getNumberOfRequiredParameters(), $r->getName());
$r = new ReflectionFunction('f');
var_dump($r->getName(), $r->isVariadic(), $r->getNumberOfRequiredParameters());
foreach ($r->getParameters() as $p) {
    var_dump($p->getName(), $p->getPosition(), $p->isOptional(), $p->isPassedByReference(), $p->isVariadic());
}
$m = fn ($a) => 1;
$g = ($m ?: $c)(5);
var_dump($g);
$h = f(...);
var_dump((new ReflectionFunction($h))->getNumberOfParameters());

$w = array_walk_recursive(...);
$data = ['a' => [1, 2], 'b' => 3];
$w($data, function ($v, $k) { echo "$k=$v\n"; });
$s = 'sort';
$arr = [3, 1, 2];
var_dump(function_exists('sort'), is_callable('array_push'));
$f = 'array_walk';
$f($arr, function ($v) { echo $v, "\n"; });
echo implode(',', array_map('trim', [' a ', 'b '])), "\n";

// IteratorIterator reads the inner element once per step (a stream that reaches EOF on its last line)
class LineStream implements Iterator
{
    private $fp;
    private int $n = 0;
    private string|false|null $line = null;

    public function __construct(string $data)
    {
        $this->fp = fopen('php://memory', 'w+');
        fwrite($this->fp, $data);
    }

    public function rewind(): void
    {
        rewind($this->fp);
        $this->n = 0;
        $this->line = null;
    }

    public function valid(): bool
    {
        return !feof($this->fp);
    }

    public function current(): mixed
    {
        $this->line ??= fgets($this->fp);
        return $this->line === false ? false : rtrim($this->line);
    }

    public function key(): mixed
    {
        return $this->n;
    }

    public function next(): void
    {
        $this->n++;
        $this->line = null;
    }
}
foreach (new IteratorIterator(new LineStream("a\nb\nc\n")) as $k => $v) {
    echo "$k=", json_encode($v), ' ';
}
echo "\n";
$it = new IteratorIterator(new ArrayIterator(['x' => 1, 'y' => 2]));
var_dump($it->valid(), $it->current());
$it->rewind();
var_dump($it->valid(), $it->key(), $it->current());
$inner = new ArrayIterator([1, 2, 3, 4]);
$nr = new NoRewindIterator($inner);
$nr->next();
foreach ($nr as $v) {
    echo $v;
}
echo "\n";
foreach (new LimitIterator(new ArrayIterator(['a', 'b', 'c', 'd', 'e']), 1, 3) as $k => $v) {
    echo "$k:$v ";
}
echo "\n";
