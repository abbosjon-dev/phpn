<?php
// phpn-test: web-release-opt (the depths below are measured against -O3 stack frames)
// deep recursion in code made at run time, and recursion that crosses between compiled and interpreted functions
// (depths stay within what the web target's 4 MB C stack holds: about 1000 interpreted calls)

$nl = str_repeat("\n", count($argv) + 1); // nothing below is known at compile time

function compiled_down(int $n): int
{
    $f = 'interp_down';      // declared by eval code below: called by name
    return $n <= 0 ? 0 : 1 + $f($n - 1);
}

eval($nl . <<<'PHP'
function depth(int $n): int { return $n === 0 ? 0 : 1 + depth($n - 1); }
echo depth(600), "\n";

function sum_list(array $xs): int { return $xs === [] ? 0 : $xs[0] + sum_list(array_slice($xs, 1)); }
echo sum_list(range(1, 400)), "\n";

// mutual recursion between an interpreted and a compiled function
function interp_down(int $n): int { return $n <= 0 ? 0 : 1 + compiled_down($n - 1); }
echo interp_down(500), "\n";

// recursion through closures, methods, static methods and array_map callbacks
$fib = function (int $n) use (&$fib) { return $n < 2 ? $n : $fib($n - 1) + $fib($n - 2); };
echo $fib(20), "\n";
class Node {
    public array $kids = [];
    public static function build(int $depth): Node { $n = new Node(); if ($depth > 0) { $n->kids[] = static::build($depth - 1); $n->kids[] = self::build($depth - 1); } return $n; }
    public function count(): int { return 1 + array_sum(array_map(fn ($k) => $k->count(), $this->kids)); }
    public function height(): int { $h = 0; foreach ($this->kids as $k) { $h = max($h, $k->height()); } return $h + 1; }
}
$tree = Node::build(10);
echo $tree->count(), ' ', $tree->height(), "\n";

// a deep chain of objects walked recursively
class Link { public ?Link $next = null; public function __construct(public int $v) {} public function len(): int { return 1 + ($this->next?->len() ?? 0); } }
$head = new Link(0);
$cur = $head;
for ($i = 1; $i < 500; $i++) { $cur->next = new Link($i); $cur = $cur->next; }
echo $head->len(), "\n";

// Ackermann: many short calls, deep enough to exercise frame reuse
function ack(int $m, int $n): int { if ($m === 0) return $n + 1; if ($n === 0) return ack($m - 1, 1); return ack($m - 1, ack($m, $n - 1)); }
echo ack(2, 200), "\n";

// an exception thrown at the bottom of a deep recursion, caught at the top, with finally on every level
$unwound = 0;
function dive(int $n, int &$unwound) { try { if ($n === 0) throw new RuntimeException('bottom'); dive($n - 1, $unwound); } finally { $unwound++; } }
try { dive(200, $unwound); } catch (RuntimeException $e) { echo $e->getMessage(), ' unwound=', $unwound, "\n"; }

// a generator that recurses through yield from
function walk(int $d) { yield $d; if ($d > 0) { yield from walk($d - 1); } }
echo array_sum(iterator_to_array(walk(200), false)), "\n";
PHP);

// eval nested inside eval, inside recursion
function nest(int $n, string $nl): int
{
    return $n === 0 ? 0 : eval($nl . 'return 1 + nest($n - 1, $nl);');
}
echo nest(50, $nl), "\n";
