<?php
function f($a, $b = 2) {
    $c = $a + $b;
    // a variable that is never assigned on this path is listed (as null) by phpn: see docs/language/limitations.md
    $relation = $a > 5 ? null : $a;
    return [array_keys(get_defined_vars()), array_key_exists('relation', get_defined_vars())];
}
echo json_encode(f(1)), "\n";
echo json_encode(f(9)), "\n";
class K {
    public $p = 1;
    public function m($x) {
        foreach ([1, 2] as $i) {
            $y = $x * $i;
        }
        return get_defined_vars();
    }
}
var_dump((new K)->m(3));
$fn = function ($z) use (&$fn) { $w = $z; return array_keys(get_defined_vars()); };
echo json_encode($fn(1)), "\n";
