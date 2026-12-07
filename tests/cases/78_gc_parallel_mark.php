<?php
// The GC marks big heaps with several threads (runtime/gc.c): PHPN_GC_THREADS=4 forces that for every collection,
// also for small heaps and under PHPN_GC_STRESS. Object graphs, long linked lists, big packed and hash arrays (split
// into pieces while marking), closures, generators and __destruct must all survive exactly as before.
putenv('PHPN_GC_THREADS=4');

final class Node
{
    public ?Node $next = null;
    public array $data = [];

    public function __construct(public int $v)
    {
    }
}

final class Tracked
{
    public static int $destroyed = 0;

    public function __construct(public string $name)
    {
    }

    public function __destruct()
    {
        self::$destroyed++;
    }
}

function chain(int $n): Node
{
    $head = new Node(0);
    $cur = $head;
    for ($i = 1; $i < $n; $i++) {
        $cur->next = new Node($i);
        $cur = $cur->next;
        if ($i % 100 === 0) {
            $cur->data = ['i' => $i, 's' => str_repeat('x', $i % 50), 'list' => range(0, $i % 20)];
        }
    }
    return $head;
}

function gen(int $n): Generator
{
    $keep = [];
    for ($i = 0; $i < $n; $i++) {
        $keep[] = new Node($i);
        yield $i => count($keep);
    }
}

$list = chain(1000);
$big = [];
for ($i = 0; $i < 1000; $i++) {
    $big[] = "s$i";
}
$hash = [];
for ($i = 0; $i < 1000; $i++) {
    $hash["k$i"] = new Node($i);
}
$ints = range(1, 5000);
$closures = [];
for ($i = 0; $i < 300; $i++) {
    $n = new Node($i);
    $closures[] = fn () => $n->v * 2;
}
$g = gen(500);
$gsum = 0;
foreach ($g as $k => $c) {
    $gsum += $c;
    if ($k % 100 === 0) {
        gc_collect_cycles();
    }
}
for ($round = 0; $round < 5; $round++) {
    $garbage = [];
    for ($i = 0; $i < 1000; $i++) {
        $garbage[] = ['n' => new Node($i), 's' => "g$i"];
    }
    $t = new Tracked("t$round");
    unset($t, $garbage);
    gc_collect_cycles();
}

$sum = 0;
for ($n = $list; $n !== null; $n = $n->next) {
    $sum += $n->v + count($n->data);
}
$c = 0;
foreach ($closures as $f) {
    $c += $f();
}
$h = 0;
foreach ($hash as $k => $node) {
    $h += $node->v + strlen($k);
}
echo "list=$sum big=", count($big), ' ', $big[999], " hash=$h ints=", array_sum($ints), " closures=$c gen=$gsum\n";
echo 'destroyed=', Tracked::$destroyed >= 4 ? 'yes' : 'no', "\n";
