<?php
// eval() interpreter benchmark: nested loops, integer and float arithmetic, comparisons.
$n = 1499 + count($argv);
$code = <<<'PHP'
$sum = 0;
$f = 0.0;
for ($i = 0; $i < @N@; $i++) {
    for ($j = 0; $j < 1000; $j++) {
        $sum += ($i * $j) % 7;
        if ($j & 1) { $f += 0.5; } else { $sum--; }
    }
}
$k = 0;
while ($k < 1000000) { $k += 3; }
return "$sum $f $k";
PHP;
echo 'loops: ', eval(str_replace('@N@', (string)$n, $code)), "\n";
