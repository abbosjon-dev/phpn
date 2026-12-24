<?php
// foreach by reference: leaving the loop by break, continue N, return, an exception or a generator, and the arrays it
// iterated are modified afterwards (no stale iterator moves anything)

function firstBig(array &$a) {
    foreach ($a as $k => &$v) {
        foreach ($a as &$w) {
            if ($w > 2) return $k;
        }
    }
    return -1;
}
$a = [1, 2, 3, 4];
echo firstBig($a), "\n";
$a[] = 5;
unset($a[0]);
for ($i = 0; $i < 10; $i++) $a[] = $i;
echo json_encode($a), "\n";

function thrower(array &$a) {
    foreach ($a as &$v) {
        if ($v == 2) throw new Exception("at $v");
        $v *= 10;
    }
}
$a = [1, 2, 3];
for ($round = 0; $round < 3; $round++) {
    try { thrower($a); } catch (Exception $e) { echo $e->getMessage(), ' '; }
}
for ($i = 0; $i < 10; $i++) $a[] = $i;
unset($a[1]);
echo json_encode($a), "\n";

// continue 2 / break 2 out of an inner foreach by reference
$a = [1, 2, 3];
$b = ['x', 'y'];
foreach ($a as &$v) {
    foreach ($b as &$w) {
        if ($v == 1) continue 2;
        if ($v == 3) break 2;
        $w .= $v;
    }
}
unset($v, $w);
$b[] = 'z';
array_shift($b);
echo json_encode($a), json_encode($b), "\n";

// a generator suspended inside a foreach by reference
function gen(array &$a) {
    foreach ($a as $k => &$v) {
        $v = strtoupper($v);
        yield $k => $v;
    }
}
$arr = ['a', 'b', 'c', 'd'];
foreach (gen($arr) as $k => $v) {
    echo "$k:$v ";
    if ($k == 0) $arr[] = 'e';
    if ($k == 2) break;
}
echo json_encode($arr), "\n";
$g = gen($arr);
$g->current();
unset($g);
gc_collect_cycles();
$arr[] = 'f';
array_pop($arr);
echo json_encode($arr), "\n";

// try / finally inside the loop
function fin(array $a) {
    foreach ($a as &$v) {
        try {
            if ($v == 2) return "ret $v";
        } finally {
            echo "finally $v ";
        }
    }
    return 'end';
}
echo fin([1, 2, 3]), "\n";

// a loop over an empty array leaves $v alone
$x = 5;
$v = &$x;
foreach ([] as &$v) {}
$v = 6;
echo $x, "\n";
unset($v);

// many loops that leave early do not slow anything down or leak
$a = range(1, 50);
$sum = 0;
for ($i = 0; $i < 20000; $i++) {
    foreach ($a as &$v) { $sum += $v; if ($v == 3) break; }
}
unset($v);
echo $sum, "\n";

// by-reference foreach over properties and static arrays
class Bag { public array $items = [1, 2, 3]; static array $s = ['p', 'q']; }
$o = new Bag;
foreach ($o->items as $k => &$v) { if ($k == 0) $o->items[] = 4; $v *= 2; }
unset($v);
foreach (Bag::$s as &$v) { $v .= '!'; if ($v == 'p!') Bag::$s[] = 'r'; }
unset($v);
echo json_encode($o->items), json_encode(Bag::$s), "\n";

// a list() target by reference
$pairs = [[1, 2], [3, 4]];
foreach ($pairs as [&$p, $q]) { $p += $q; }
unset($p);
echo json_encode($pairs), "\n";

// a reference taken to the bound element inside the loop stays linked after it
$a = [1, 2];
foreach ($a as &$n) { $y = &$n; }
var_dump($y); $y = 5; var_dump($a);
function capture_in_loop() { $a = [1, 2]; foreach ($a as &$n) { $y = &$n; } var_dump($y); $y = 7; $a[] = 3; $y = 8; var_dump($a); }
capture_in_loop();
$b = [1, 2];
foreach ($b as &$n) { $o = new stdClass; $o->p = &$n; }
$b[] = 9; $o->p = 'P'; var_dump($b[1]);
$tree = ['x' => ['c' => []], 'y' => ['c' => []]];
foreach ($tree as $k => &$n) {
    if ($k === 'y') $tree['x']['c'][] = &$n;
}
unset($n);
$tree['y']['c'][] = 'leaf';
echo json_encode($tree), "\n";

// goto out of by-reference loops
function goto_out(array $a) {
    $n = 0;
    again:
    foreach ($a as $k => &$v) {
        foreach ($a as &$w) {
            if ($n++ < 3) goto again;
            if ($n > 6) goto out;
        }
    }
    out:
    $a[] = 'x';
    unset($v, $w);
    return [$n, $a];
}
for ($i = 0; $i < 3; $i++) { echo json_encode(goto_out([1, 2, 3])), "\n"; }

// a closure that uses the bound variable by reference
function closure_capture() {
    $a = [1, 2];
    foreach ($a as &$v) { $f = function () use (&$v) { return $v; }; $g = fn() => $v; }
    for ($i = 0; $i < 20; $i++) $a[] = $i;
    $v = 'changed';
    var_dump($f(), $g(), $a[1]);
    $a[1] = 'again';
    var_dump($f());
}
closure_capture();
