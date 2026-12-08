<?php
// Constant array literals are built once and shared (CodeGen arrayLit(), runtime phpn_const_arr()): every write to
// a copy, nested arrays included, must separate it, so the next evaluation of the literal sees the original.
function cfg() { return ['a' => 1, 'b' => [2, 3], 'c' => ['x' => 'y']]; }
for ($i = 0; $i < 3; $i++) {
    $c = cfg();
    $c['a'] += $i;
    $c['b'][] = $i;
    $c['c']['x'] .= $i;
    unset($c['b'][0]);
    echo json_encode($c), "\n";
}
function srt() { $a = [3, 1, 2]; sort($a); return $a; }
echo json_encode(srt()), json_encode(srt()), "\n";
function refs() { $a = ['p' => [1, 2], 'q' => 5]; foreach ($a as &$v) { if (is_array($v)) $v[] = 9; else $v++; } unset($v); return $a; }
echo json_encode(refs()), json_encode(refs()), "\n";
function byref(array &$a) { $a[] = 'z'; array_pop($a); $a[] = 'w'; }
function br() { $a = ['k', 'l']; byref($a); return $a; }
echo json_encode(br()), json_encode(br()), "\n";
function inner() { $a = ['m' => [1]]; $a["m"][] = 2; return $a; }
echo json_encode(inner()), json_encode(inner()), "\n";
function shuf() { $a = [1, 2, 3, 4]; array_splice($a, 1, 1); $b = array_reverse($a); $b[] = 5; return [$a, $b]; }
echo json_encode(shuf()), json_encode(shuf()), "\n";
$x = ['html', 'js', 'css'];
var_dump(in_array('js', ['html', 'js', 'css'], true), in_array('xx', $x, true));
class K { public $p = ['a' => [1]]; public static $s = [1, 2]; const C = ['q' => 1]; }
$k1 = new K; $k1->p['a'][] = 2; $k2 = new K; echo json_encode($k1->p), json_encode($k2->p), "\n";
K::$s[] = 3; echo json_encode(K::$s), json_encode(K::C), "\n";
function st() { static $s = ['n' => 0]; $s['n']++; return $s; }
st(); echo json_encode(st()), "\n";
$g = function () { $a = [1, 2]; $a[] = 3; return $a; };
echo json_encode($g()), json_encode($g()), "\n";
function nest() { return [[1, [2, [3]]], 'k' => ['d' => [4]]]; }
$n = nest(); $n[0][1][1][] = 'X'; $n['k']['d'][0] = 'Y'; echo json_encode($n), json_encode(nest()), "\n";
function keys() { $a = ['x' => 1, 'y' => 2, 'z' => 3]; next($a); next($a); return key($a); }
echo keys(), keys(), "\n";
$h = ['one' => 1, 'two' => 2, 'three' => 3, 'four' => 4]; $h2 = $h; unset($h2['two']); $h3 = $h; $h3['five'] = 5; $h4 = $h3; $h4['six'] = 6;
echo json_encode($h), json_encode($h2), json_encode($h3), json_encode($h4), isset($h4['three']) ? 'y' : 'n', "\n";
