<?php
// closures with `return` defined in a require'd file (regression: the return was compiled as the include's return)

$r = require __DIR__ . '/inc.php';
echo $size(2), ' ', $size(0), "\n";
echo implode(', ', $nested([2, 5])), "\n";
echo $guarded(0), ' ', $guarded(1), "\n";
$g = $gen();
foreach ($g as $v) {
    echo "yield $v\n";
}
echo $g->getReturn(), "\n";
echo (new IncShape())->kind(3), ' ', (new IncShape())->kind(5), "\n";
echo inc_sign(-4), inc_sign(4), "\n";
echo implode(',', array_keys($r)), ' ', $r['size'](9), "\n";
