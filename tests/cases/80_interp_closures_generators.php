<?php
// closures and generators in code made at run time (the bytecode interpreter, docs/language/eval-include.md)

$nl = str_repeat("\n", count($argv) + 1); // nothing below is known at compile time

// closures: by-value and by-reference captures, $this binding, static closures, arrow functions
eval($nl . <<<'PHP'
$base = 10;
$add = function (int $x) use ($base) { return $x + $base; };
$base = 99; // by-value capture keeps 10
echo $add(5), "\n";

$count = 0;
$inc = function () use (&$count) { $count++; return $count; };
$inc(); $inc();
echo "count=$count ", $inc(), "\n";

$mul = 3;
$arrow = fn ($v) => $v * $mul;          // arrow functions capture by value automatically
echo implode(',', array_map($arrow, [1, 2, 3])), "\n";
$nested = fn ($a) => fn ($b) => $a + $b + $mul;
echo $nested(1)(2), "\n";

class Counter {
    private int $n = 0;
    public function incrementer(): Closure { return function (int $by = 1) { $this->n += $by; return $this->n; }; }
    public static function make(): static { return new static(); }
}
$c = Counter::make();
$f = $c->incrementer();
$f(); $f(5);
echo $f(), "\n";
$g = Closure::bind(function () { return $this->n; }, $c, Counter::class);
echo "bound ", $g(), "\n";

$st = static fn () => isset($this) ? 'this' : 'no this';
echo $st(), "\n";

// closures passed to and returned from compiled builtins
$words = ['pear', 'fig', 'banana', 'kiwi'];
usort($words, fn ($a, $b) => strlen($a) <=> strlen($b) ?: strcmp($a, $b));
echo implode(' ', $words), "\n";
echo implode(',', array_filter([1, 2, 3, 4, 5, 6], function ($v) { return $v % 2 === 0; })), "\n";
$compose = function (callable ...$fs) { return function ($x) use ($fs) { foreach ($fs as $f) { $x = $f($x); } return $x; }; };
echo $compose('strrev', 'strtoupper', fn ($s) => "[$s]")('abc'), "\n";

// a closure that captures a closure, and recursion through a by-reference captured variable
$fact = function ($n) use (&$fact) { return $n <= 1 ? 1 : $n * $fact($n - 1); };
echo $fact(10), "\n";

// first-class callable syntax
$len = strlen(...);
$mk = (new Counter())->incrementer(...);
echo $len('hello'), ' ', $mk()(4), "\n";
PHP);

// generators: keys, send(), return values, yield from, generators in methods
eval($nl . <<<'PHP'
function gen_range(int $a, int $b, int $step = 1) {
    for ($i = $a; $i <= $b; $i += $step) {
        yield $i;
    }
    return 'done';
}
$g = gen_range(1, 10, 3);
foreach ($g as $k => $v) { echo "$k=>$v "; }
echo $g->getReturn(), "\n";

function gen_keys() { yield 'a' => 1; yield 'b' => 2; yield 3; }
foreach (gen_keys() as $k => $v) { echo "$k:$v "; }
echo "\n";

function accumulator() {
    $total = 0;
    while (true) {
        $x = yield $total;
        if ($x === null) { return $total; }
        $total += $x;
    }
}
$acc = accumulator();
$acc->current();
$acc->send(5);
$acc->send(10);
echo $acc->current(), "\n";
$acc->send(null);
echo 'ret ', $acc->getReturn(), ' valid ', var_export($acc->valid(), true), "\n";

function inner() { yield 1; yield 2; return 'inner-ret'; }
function outer() { $r = yield from inner(); yield 3; yield $r; yield from [10, 20]; }
foreach (outer() as $v) { echo $v, ' '; }
echo "\n";

class Tree {
    public function __construct(public $v, public array $kids = []) {}
    public function walk() { yield $this->v; foreach ($this->kids as $k) { yield from $k->walk(); } }
}
$t = new Tree(1, [new Tree(2, [new Tree(3)]), new Tree(4)]);
echo implode(',', iterator_to_array($t->walk(), false)), "\n";

// a generator closure, by-reference capture, finally on completion
$log = [];
$gc = function () use (&$log) {
    try { yield 1; yield 2; yield 3; } finally { $log[] = 'cleanup'; }
};
$it = $gc();
foreach ($it as $v) {}
echo implode(',', $log), "\n";

// lazy infinite generator with a limit
function naturals() { $i = 0; while (true) { yield $i++; } }
$out = [];
foreach (naturals() as $n) { if ($n > 5) break; $out[] = $n * $n; }
echo implode(' ', $out), "\n";
PHP);

// generator made by eval code, driven by compiled code
$gen = eval($nl . 'return (function () { $x = yield "first"; echo "got $x\n"; yield "second"; })();');
echo $gen->current(), "\n";
echo $gen->send('hello'), "\n";
