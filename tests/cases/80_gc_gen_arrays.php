<?php
// Generational GC and big arrays (blocks over 2 KB are allocated separately and write-protected per 16 KB grain):
// old big arrays whose elements are replaced by young strings, arrays and objects at scattered positions, sorted in
// place, grown (reallocated) while minor collections run, copied on write, and young big arrays stored into old
// ones. A missed grain would free a young value that only the old array references. Real PHP ignores the variables.
putenv('PHPN_GC=generational');
putenv('PHPN_GC_NURSERY=131072');
putenv('PHPN_GC_THRESHOLD=2097152');
putenv('PHPN_GC_ADAPT=0');
gc_collect_cycles();

final class P
{
    public function __construct(public int $x, public string $tag)
    {
    }
}

$seed = 3;
function rnd(int $n): int
{
    global $seed;
    $seed = ($seed * 1103515245 + 12345) & 0x7fffffff;
    return ($seed >> 8) % $n;
}

function churn(int $n): int
{
    $t = 0;
    for ($i = 0; $i < $n; $i++) {
        $t += strlen(str_repeat('q', 5 + $i % 30) . $i);
    }
    return $t;
}

function digest(array $a): int
{
    $h = 0;
    foreach ($a as $k => $v) {
        $x = match (true) {
            is_int($v) => $v,
            is_string($v) => strlen($v) * 7 + ord($v[0] ?? 'a'),
            is_array($v) => count($v) * 11 + (is_string($v[0] ?? null) ? strlen($v[0]) : 0),
            $v instanceof P => $v->x * 3 + strlen($v->tag),
            default => 1,
        };
        $h = ($h * 31 + (is_int($k) ? $k : strlen($k)) + $x) % 1000000007;
    }
    return $h;
}

// 1. a packed array of 40000 ints, old; young values written at scattered indexes
$big = range(0, 39999);
gc_collect_cycles();
for ($i = 0; $i < 8000; $i++) {
    $j = rnd(40000);
    $big[$j] = match ($i % 3) {
        0 => "s$i-" . str_repeat('v', rnd(40)),
        1 => ['n' => $i, "a$i", str_repeat('w', rnd(20))],
        2 => new P($i, "p$i"),
    };
    churn(4);
}
echo "packed: ", digest($big), "\n";

// 2. an old hash map (string keys) updated with young keys and values, entries removed and re-added
$map = [];
for ($i = 0; $i < 20000; $i++) {
    $map["key-$i"] = $i;
}
gc_collect_cycles();
for ($i = 0; $i < 10000; $i++) {
    $k = 'key-' . rnd(30000);
    if (rnd(5) === 0) {
        unset($map[$k]);
    } else {
        $map[$k] = ["val-$i", str_repeat('m', rnd(25))];
    }
    churn(3);
}
ksort($map);
echo "map: ", count($map), ' ', digest($map), "\n";

// 3. sorting an old array of young strings in place, and usort with young objects
$words = [];
for ($i = 0; $i < 15000; $i++) {
    $words[] = 'w' . rnd(100000);
}
gc_collect_cycles();
for ($i = 0; $i < 15000; $i += 3) {
    $words[$i] = 'fresh-' . rnd(100000) . str_repeat('x', rnd(5));
}
sort($words);
churn(2000);
$objs = [];
for ($i = 0; $i < 6000; $i++) {
    $objs[] = new P(rnd(1000), "o$i");
}
usort($objs, fn (P $a, P $b) => $a->x <=> $b->x ?: strcmp($a->tag, $b->tag));
churn(2000);
echo "sorted: ", digest($words), ' ', digest($objs), "\n";

// 4. an array growing while it is old: each reallocation copies it into a young block
$grow = [];
gc_collect_cycles();
for ($i = 0; $i < 30000; $i++) {
    $grow[] = $i % 4 ? $i : new P($i, str_repeat('g', $i % 17));
    if ($i % 50 === 0) {
        churn(20);
    }
}
echo "grown: ", digest($grow), "\n";

// 5. copy on write: young copies of old big arrays, modified, stored into an old array of arrays
$shelf = [[], [], [], []];
gc_collect_cycles();
for ($r = 0; $r < 12; $r++) {
    $copy = $big;                 // shares the old array
    $copy[rnd(40000)] = "changed-$r"; // separates: a young copy
    $shelf[$r % 4] = $copy;
    $shelf[$r % 4][] = new P($r, "r$r");
    churn(300);
}
$h = 0;
foreach ($shelf as $s) {
    $h = ($h * 17 + digest($s)) % 1000000007;
}
echo "copies: $h ", digest($big), "\n";
gc_collect_cycles();
echo "done: ", count($grow) + count($words) + count($shelf[0]), "\n";
