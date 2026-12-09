<?php
// anonymous classes declared by separate eval() calls are separate classes
$a = eval('return new class { public $x = 1; };');
$b = eval('return new class { public $y = 2; };');
var_dump($a->x, $b->y, $a instanceof $b);
$c = [];
for ($i = 0; $i < 3; $i++) {
    // the same eval()'d source each time
    $c[] = eval('return new class { function f() { return 3; } };');
}
var_dump($c[0]->f(), $c[2]->f(), count($c));
$d = eval('return new class extends ArrayObject {};');
var_dump($d instanceof ArrayObject, str_starts_with(get_class($d), 'ArrayObject@anonymous'));
