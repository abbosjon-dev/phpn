<?php
for ($i = 0; $i < 20; $i++) {
    if ($i % 15 == 0) echo "FizzBuzz ";
    elseif ($i % 5 == 0) echo "Buzz ";
    else if ($i % 3 == 0) echo "Fizz ";
    else echo $i, " ";
}
echo "\n";
$i = 0;
while (true) {
    $i++;
    if ($i > 10) break;
    if ($i % 2) continue;
    echo $i, ",";
}
echo "\n";
$j = 0;
do { echo $j; $j++; } while ($j < 5);
echo "\n";
for ($a = 0; $a < 3; $a++) {
    for ($b = 0; $b < 3; $b++) {
        if ($b == 2) continue 2;
        if ($a == 2) break 2;
        echo "$a$b ";
    }
}
echo "\n";
for ($i = 0, $k = 10; $i < $k; $i += 3, $k--) echo "$i-$k ";
echo "\n";
foreach ([1, 'a', 2.5, null, true] as $v) {
    switch ($v) {
        case 1: echo "one"; break;
        case 'a':
        case 'b': echo "letter"; break;
        case 2.5: echo "fraction";
        case 99: echo "(fallthrough)"; break;
        default: echo "other";
    }
    echo " ";
}
echo "\n";
foreach ([1, 2, 3, 10] as $n) {
    echo match(true) {
        $n < 2 => "small",
        $n < 5, $n == 7 => "medium",
        default => "large",
    }, " ";
}
echo match(3) { 1, 2 => 'a', 3 => 'b' }, "\n";
$x = null;
echo $x ?? "default", " ", $undefined ?? "none", " ", $x ?: "elvis", " ", 0 ?: 5, "\n";
$arr = ['a' => ['b' => null]];
echo $arr['a']['b'] ?? 'nested-null', " ", $arr['q']['w'] ?? 'nested-missing', "\n";
$arr['c'] ??= 'set'; $arr['c'] ??= 'not-set';
echo $arr['c'], "\n";
if ($i > 5):
    echo "alt if\n";
elseif ($i > 2):
    echo "alt elseif\n";
else:
    echo "alt else\n";
endif;
foreach ([1, 2] as $v): echo "alt foreach $v\n"; endforeach;
$w = 0;
while ($w < 2): echo "alt while $w\n"; $w++; endwhile;
for ($f = 0; $f < 2; $f++): echo "alt for $f\n"; endfor;
switch (2):
    case 1: echo "one\n"; break;
    case 2: echo "two\n"; break;
endswitch;
echo (true && false) ? "y" : "n", (true || false) ? "y" : "n", (true xor true) ? "y" : "n", !0 ? "y" : "n", "\n";
$t = true and false;
var_dump($t);
$c = 0;
$c > 0 or $c = 42;
echo $c, "\n";
