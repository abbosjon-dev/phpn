<?php
// eval() of code computed at run time: phpn runs the code a build hook compiled in (eval_codes.php)

$a = 6;
$b = 7;
foreach (['+', '*'] as $op) {
    echo "$a $op $b = ", eval("return \$a $op \$b;"), "\n";
}

$rows = [['qty' => 2, 'price' => 10], ['qty' => 3, 'price' => 5]];
$code = '$total = 0; foreach ($rows as $r) { $total += $r["qty"] * $r["price"]; } return $total;';
echo 'total: ', eval($code), ' (and $total in this scope: ', $total, ")\n";

// the same class declaration under another name (twig names template classes by a hash): an alias of the compiled one
$version = 'v' . (1 + 1);
$cls = "Greeter_$version";
var_dump(class_exists($cls, false));
eval('class ' . $cls . ' { public function hi(string $who): string { return "hi $who from " . self::class; } }');
var_dump(class_exists($cls, false));
$g = new $cls();
echo str_replace('Greeter_v1', 'Greeter_v2', $g->hi('there')), "\n";
