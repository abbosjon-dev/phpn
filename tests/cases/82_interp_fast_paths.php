<?php
// eval() interpreter fast paths: generators that run on the consumer's stack (no try around a yield, no yield from),
// constant array literals shared between evaluations, call arguments computed into their slots (one move
// instruction for consecutive variables and constants), $this->prop in one instruction, closure calls whose
// by-reference check is cached per call site.

class Base
{
    public $name = 'base';
    public function items(int $n) { foreach (range(1, $n) as $i) { yield $i; } }
}

$nl = str_repeat("\n", count($argv) + 1); // nothing below is known at compile time: it runs in the interpreter
eval($nl . <<<'PHP'
// ---- generators ----
function keys() {
    yield 'a' => 1;
    yield 2;
    yield 10 => 3;
    yield 4;
    $x = yield;
    yield 'x' => $x;
    return 'done';
}
$g = keys();
foreach ($g as $k => $v) { echo var_export($k, true), '=', var_export($v, true), ' '; }
echo "\nreturn: ", $g->getReturn(), "\n";

function echoer() {
    $log = [];
    while (true) {
        $v = yield count($log);
        if ($v === null) break;
        $log[] = strtoupper($v);
    }
    return implode(',', $log);
}
$g = echoer();
echo $g->current(), ' ';
echo $g->send('a'), ' ', $g->send('b'), ' ', $g->send('c'), "\n";
$g->send(null);
var_dump($g->valid());
echo $g->getReturn(), "\n";

function thrower() {
    yield 1;
    yield 2;
    echo "not reached\n";
}
$g = thrower();
echo $g->current(), "\n";
try {
    $g->throw(new RuntimeException('into'));
} catch (RuntimeException $e) {
    echo 'caught ', $e->getMessage(), "\n";
}
var_dump($g->valid());
try {
    foreach ($g as $v) { echo $v; }
    echo "empty\n";
} catch (Exception $e) {
    echo get_class($e), ': ', $e->getMessage(), "\n";
}

function failing($at) {
    for ($i = 0; ; $i++) {
        if ($i === $at) throw new LogicException("fail at $i");
        yield $i;
    }
}
try {
    foreach (failing(3) as $v) echo $v, ' ';
} catch (LogicException $e) {
    echo $e->getMessage(), "\n";
}
// an exception caught outside, then a fresh generator
$sum = 0;
foreach (failing(-1) as $v) { if ($v > 5) break; $sum += $v; }
echo "sum $sum\n";

// nested generators, each on the consumer's stack
function inner($n) { for ($i = 0; $i < $n; $i++) yield $i * 10; }
function outer() {
    foreach (inner(3) as $v) { yield $v + 1; }
    foreach (inner(2) as $k => $v) { yield "k$k" => $v; }
}
foreach (outer() as $k => $v) echo "$k:$v ";
echo "\n";

// a generator with a try (runs on its own stack) and one with yield from
function tried() {
    try { yield 1; yield 2; } finally { echo "[finally]"; }
    yield 3;
}
foreach (tried() as $v) echo $v;
echo "\n";
function delegating() { yield 0; $r = yield from inner(3); yield 99; }
echo implode(',', iterator_to_array(delegating(), false)), "\n";
// a native generator delegating to an interpreted one, and the reverse
function wrapNative() { yield from (new Base)->items(3); yield 'end'; }
echo implode(',', iterator_to_array(wrapNative(), false)), "\n";

// closures: captured by value and by reference, $this, static
$base = 5;
$counter = 0;
$gen = function ($n) use ($base, &$counter) {
    for ($i = 0; $i < $n; $i++) { $counter++; yield $base + $i; }
};
echo implode(',', iterator_to_array($gen(4))), " counter=$counter\n";
class Pager {
    private $rows;
    public function __construct($rows) { $this->rows = $rows; }
    public function pages($size) {
        $page = [];
        foreach ($this->rows as $r) {
            $page[] = $r;
            if (count($page) === $size) { yield $page; $page = []; }
        }
        if ($page) yield $page;
    }
    public static function count($n) { for ($i = 1; $i <= $n; $i++) yield static::class . $i; }
}
foreach ((new Pager(range(1, 7)))->pages(3) as $p) echo json_encode($p);
echo "\n", implode(' ', iterator_to_array(Pager::count(3))), "\n";

// default and variadic parameters, by-reference parameter
function params($a, $b = 'B', ...$rest) { yield $a; yield $b; yield count($rest); }
echo implode(',', iterator_to_array(params('A'), false)), ' ', implode(',', iterator_to_array(params(1, 2, 3, 4), false)), "\n";
function byref(&$out) { $out = 'set'; yield 1; $out = 'again'; }
$o = null;
$g = byref($o);
$g->current();
echo $o, ' ';
$g->next();
echo $o, "\n";

// a generator left suspended while lots of garbage is made (its frame must stay alive)
function holder() {
    $big = [];
    for ($i = 0; $i < 200; $i++) $big[] = str_repeat((string)$i, 20);
    $obj = new ArrayObject(['k' => 'kept']);
    yield count($big);
    yield $big[199] . $obj['k'];
}
$hs = [];
for ($i = 0; $i < 50; $i++) { $h = holder(); $h->current(); $hs[] = $h; }
$junk = [];
for ($i = 0; $i < 20000; $i++) { $junk[$i % 100] = [str_repeat('x', $i % 50), $i]; }
gc_collect_cycles();
$ok = 0;
foreach ($hs as $h) { $h->next(); if ($h->current() === str_repeat('199', 20) . 'kept') $ok++; }
echo "suspended ok: $ok\n";

// a generator that is never started, one run twice
$never = keys();
unset($never);
$g = inner(2);
foreach ($g as $v) {}
try { foreach ($g as $v) {} } catch (Exception $e) { echo $e->getMessage(), "\n"; }

// a generator resumed from inside itself
function selfish() { global $sg; yield 1; $sg->next(); yield 2; }
$sg = selfish();
try { foreach ($sg as $v) echo $v; } catch (Error $e) { echo ' ', $e->getMessage(), "\n"; }

// generator in a generator expression position: yield as an argument
function argyield() { $r = strtoupper(yield 'q'); yield $r; }
$g = argyield();
echo $g->current(), $g->send('answer'), "\n";

// ---- constant array literals ----
function lit() { return ['a' => 1, 'b' => [1, 2, 3], 'c' => null, 5 => true, 'f' => 1.5]; }
for ($i = 0; $i < 3; $i++) {
    $x = lit();
    $x['a'] += $i;
    $x['b'][] = $i;
    $x['b'][0] = 'changed';
    $x[] = 'pushed';
    sort($x['b']);
    echo json_encode($x), "\n";
}
echo json_encode(lit()), "\n";
function refs() {
    $a = [1, 2, 3];
    foreach ($a as &$v) { $v *= 2; }
    unset($v);
    $b = [1, 2, 3];
    $r = &$b[1];
    $r = 'ref';
    return [$a, $b, [1, 2, 3]];
}
echo json_encode(refs()), json_encode(refs()), "\n";
function deflt($opts = ['x' => [1]]) { $opts['x'][] = 2; return $opts; }
echo json_encode(deflt()), json_encode(deflt()), "\n";
function statf() { static $s = ['n' => 0]; $s['n']++; return $s; }
statf(); echo json_encode(statf()), "\n";
$lits = [];
for ($i = 0; $i < 3; $i++) { $l = ['k' => [$i > 5 ? 1 : 0]]; $l['k'][] = $i; $lits[] = $l; }
echo json_encode($lits), json_encode(['1' => 'a', '01' => 'b', -3 => 'c', 'd']), json_encode([[], [[]], ['' => 0]]), "\n";
$e = [];
$e[] = 1;
$e2 = [];
echo count($e), count($e2), "\n";
function mutate(array &$a) { $a[] = 'm'; }
for ($i = 0; $i < 2; $i++) { $m = ['z']; mutate($m); echo json_encode($m); }
echo "\n";

// ---- arguments ----
function show(...$a) { return json_encode($a); }
$x = 1;
echo show($x, $x = 5, $x), "\n";
$y = 1;
echo show($y, $y++, $y, ++$y, 'k', null, false, 2.5, [1, 2]), "\n";
$arr = ['k' => 'v'];
echo show($arr['k'], $arr['nope'] ?? 'dflt', $arr, $x ? 'yes' : 'no', $x ?: 'elvis'), "\n";
echo show(@$undefinedVar, 'after'), "\n";
function swap(&$a, &$b) { [$a, $b] = [$b, $a]; }
$p = 1; $q = 2;
swap($p, $q);
echo "$p $q\n";
class Holder {
    public $a = 'A';
    public $b = ['B'];
    public ?Holder $next = null;
    public function show() { return show($this->a, $this->b, $this->a . '!', $this->next?->a, $this->b[0], $this->missing ?? 'm'); }
    public function __get($n) { return "magic:$n"; }
}
$h = new Holder;
echo $h->show(), "\n";
$h->next = new Holder;
$h->next->a = 'nested';
echo $h->show(), "\n";
class Magic { public function __get($n) { return "get($n)"; } public function f() { return show($this->dynamic, $this->other); } }
echo (new Magic)->f(), "\n";
$cl = static function () { return $this->a; };
try { $cl(); } catch (Error $e) { echo $e->getMessage(), "\n"; }
echo show(...[1, 2]), show(1, ...[2, 3]), "\n";

// ---- calls of closure values: the by-reference check is cached per site ----
$byval = function ($a) { $a[] = 'v'; return count($a); };
$byref = function (&$a) { $a[] = 'r'; return count($a); };
$data = [1];
foreach ([$byval, $byref, $byval, $byref] as $f) { echo $f($data), ' '; }
echo json_encode($data), "\n";
$fns = [fn ($v) => $v * 2, 'strtoupper', fn ($v) => "<$v>"];
foreach ($fns as $f) echo $f('3'), ' ';
echo "\n";
PHP);
