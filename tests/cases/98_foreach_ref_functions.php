<?php
// foreach by reference while array functions change the array (as PHP moves its iterators)

function run(string $label, array $a, callable $f) {
    echo $label, ': ';
    $done = false;
    foreach ($a as $k => &$v) {
        echo $v, ' ';
        $f($a, $v, $done);
    }
    unset($v);
    echo '| ', json_encode($a), "\n";
}

run('shift', [1, 2, 3, 4], function (&$a, $v, &$done) { array_shift($a); });
run('shift-hash', ['a' => 1, 'b' => 2, 5 => 3, 'd' => 4], function (&$a, $v, &$done) { if (!$done) { $done = true; array_shift($a); } });
run('pop', [1, 2, 3, 4, 5], function (&$a, $v, &$done) { array_pop($a); });
run('pop-push', [1, 2, 3], function (&$a, $v, &$done) { if ($v < 10) { array_pop($a); $a[] = $v + 10; } });
run('unshift', [1, 2, 3], function (&$a, $v, &$done) { if ($v == 2) array_unshift($a, 0, 0, 0, 0, 0, 0, 0, 0); });
run('push', [1, 2, 3], function (&$a, $v, &$done) { if ($v < 3) array_push($a, $v + 10); });
run('rsort', [1, 2, 3, 4, 5, 0], function (&$a, $v, &$done) { if ($v == 3) rsort($a); });
run('sort', [5, 4, 3, 2, 1], function (&$a, $v, &$done) { if (!$done) { $done = true; sort($a); } });
run('asort', ['x' => 3, 'y' => 1, 'z' => 2], function (&$a, $v, &$done) { if (!$done) { $done = true; asort($a); } });
run('ksort', [3 => 'c', 1 => 'a', 2 => 'b'], function (&$a, $v, &$done) { if (!$done) { $done = true; ksort($a); } });
run('usort', [3, 1, 2], function (&$a, $v, &$done) { if (!$done) { $done = true; usort($a, fn($x, $y) => $x <=> $y); } });
run('splice-before', [0, 1, 2, 3, 4], function (&$a, $v, &$done) { if (!$done && $v == 3) { $done = true; array_splice($a, 1, 2); } });
run('splice-after', [0, 1, 2, 3, 4], function (&$a, $v, &$done) { if (!$done && $v == 0) { $done = true; array_splice($a, 2, 2); } });
run('splice-current', [0, 1, 2, 3, 4], function (&$a, $v, &$done) { if (!$done && $v == 2) { $done = true; array_splice($a, 1, 3); } });
run('splice-repl-before', [0, 1, 2, 3, 4], function (&$a, $v, &$done) { if (!$done && $v == 3) { $done = true; array_splice($a, 1, 2, ['x', 'y', 'z']); } });
run('splice-repl-after', [0, 1, 2, 3, 4], function (&$a, $v, &$done) { if (!$done && $v == 0) { $done = true; array_splice($a, 2, 2, ['x', 'y', 'z']); } });
run('splice-repl-current', [0, 1, 2, 3, 4], function (&$a, $v, &$done) { if (!$done && $v == 2) { $done = true; array_splice($a, 1, 3, ['x', 'y', 'z']); } });
run('splice-hash', ['a' => 0, 'b' => 1, 'c' => 2, 'd' => 3], function (&$a, $v, &$done) { if (!$done && $v == 1) { $done = true; array_splice($a, 1, 2, ['q']); } });

// array_values / array_reverse keep a reference that is still bound
$a = ['a', 'b', 'c', 'd'];
foreach ($a as &$x) {}
var_dump(array_values($a), array_reverse($a));
unset($x);

// the internal pointer of a packed array after deleting its last element (GH-13178)
$array = ['foo'];
reset($array);
for ($n = 0; $n < 6; $n++) {
    $key = key($array);
    next($array);
    echo var_export($key, true), ' ';
    unset($array[$key]);
    $array[] = 'foo';
}
echo "\n";
