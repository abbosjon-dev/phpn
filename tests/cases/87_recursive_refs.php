<?php
// Arrays that contain themselves through a reference ($a[] = &$a): every builtin that walks them must stop
// (php-src natcasesort_variation7 once printed an endless var_dump), sorting keeps the references, serialize()
// writes R: back-references and unserialize() rebuilds them, comparisons throw PHP's error.

$array = [1, 3.00, 'zero', '2'];
$array[] = &$array;
var_dump($array);
var_dump(@natcasesort($array));
var_dump($array);
print_r($array);
echo "\n";
var_export([1, 'k' => 2]); // a plain array still exports
echo "\n";
echo @var_export($array, true), "\n";
echo count($array, COUNT_RECURSIVE), "\n";
var_dump(json_encode($array), json_last_error_msg());

// every sort function keeps the self-reference (and other references) of the array it sorts
foreach (['sort', 'rsort', 'asort', 'arsort', 'ksort', 'krsort', 'natsort', 'natcasesort'] as $f) {
    $c = [3, 1, 2];
    $c[] = &$c;
    @$f($c);
    echo "$f\n";
    var_dump($c);
}
$c = [3, 1, 2];
$c[] = &$c;
shuffle($c); // random-ok: only checks that the reference survives
$c[] = 'added';
foreach ($c as $v) {
    if (is_array($v)) {
        echo 'shuffle keeps the reference: ', count($v), "\n";
    }
}
$x = 5;
$a = [3, &$x, 1];
sort($a);
$x = 99;
var_dump($a);
$a = [3, &$x, 1];
usort($a, fn ($p, $q) => $p <=> $q);
$x = 0;
var_dump($a);
$a = ['c', &$x, 'a'];
$x = 'b';
natcasesort($a);
$x = 'z';
var_dump($a);
$a = [1, &$x, 3];
array_shift($a);
$x = 6;
var_dump($a);
$a = [1, &$x];
array_unshift($a, 0);
$x = 8;
var_dump($a);
$a = [1, &$x, 3];
array_splice($a, 0, 1);
$x = 9;
var_dump($a);
$a = [2, &$x];
$b = [1, 2];
$x = 1;
array_multisort($a, $b);
$x = 7;
var_dump($a);

// called by name: by-reference builtins and functions get the variable itself
$f = 'sort';
$c = [3, 1, 2];
$f($c);
echo implode(',', $c), "\n";
function setTo5(&$v) { $v = 5; }
$g = 'setTo5';
$g($c);
var_dump($c);
$h = 'preg_match';
$h('/(b)/', 'abc', $m);
var_dump($m);

// serialize: references become R:, recursion stops at the reference
$b = [1];
$b[] = &$b;
echo serialize($b), "\n";
$x = 1;
$a = [&$x, &$x, 2, &$x];
echo serialize($a), "\n";
$o = new stdClass;
$o->a = 1;
$o->b = &$o->a;
$o->self = $o;
echo serialize($o), "\n";
echo serialize([$o, &$o, $o]), "\n";
$u = unserialize(serialize($a));
$u[0] = 9;
var_dump($u);
$v = unserialize(serialize($b));
var_dump(count($v), $v[1][1][1][0]);
class P { public $p; public $q; }
$p = new P;
$p->p = [1];
$p->q = &$p->p;
echo serialize($p), "\n";
$p2 = unserialize(serialize($p));
$p2->q[] = 2;
print_r($p2);

// walking and comparing
try {
    array_walk_recursive($b, function ($v) {});
} catch (Error $e) {
    echo $e->getMessage(), "\n";
}
$b2 = [1];
$b2[] = &$b2;
foreach (['==', '===', '<'] as $op) {
    try {
        var_dump(match ($op) { '==' => $b == $b2, '===' => $b === $b2, '<' => $b < $b2 });
    } catch (Error $e) {
        echo "$op: ", $e->getMessage(), "\n";
    }
}
var_dump($b == $b, $b === $b);
echo "Done\n";
