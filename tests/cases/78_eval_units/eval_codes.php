<?php
// build hook ("extra": {"phpn": {"eval": "eval_codes.php"}}): run by PHP when phpn builds test.php; returns the code
// the program will give eval() at run time, so phpn can compile it in
$codes = [];
foreach (['+', '*'] as $op) {
    $codes[] = "return \$a $op \$b;";
}
$codes['greeter class'] = 'class Greeter_v1 { public function hi(string $who): string { return "hi $who from " . self::class; } }';
$codes[] = '$total = 0; foreach ($rows as $r) { $total += $r["qty"] * $r["price"]; } return $total;';
return $codes;
