<?php
$a = [1, 'k' => 'v'];
$a[] = &$a;
var_dump($a);
print_r($a); echo "\n";
try { var_export($a); } catch (Throwable $e) { echo get_class($e), ": ", $e->getMessage(), "\n"; }
echo "\n";
echo json_encode($a) === false ? json_last_error_msg() : 'ok', "\n";
$o = new stdClass; $o->self = $o; $o->arr = [$o];
var_dump($o); print_r($o); echo "\n";
var_export($o); echo "\n";
$b = ['x' => 1]; $b['me'] = &$b; $c = [$b];
var_dump($c);
print_r($c); echo "\n";
$x = [[1, 2], [3]]; $x[0][] = &$x[1];
var_dump($x);
$g = ['a' => 1]; $g['g'] = &$g; $g['h'] = &$g;
print_r($g); echo "\n";
var_dump(count($g, COUNT_RECURSIVE) > 0);
