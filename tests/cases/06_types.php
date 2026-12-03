<?php
$vals = [null, true, false, 0, 1, -1, "0", "", "1", "a", "1a", " 1", "1 ", "1e1", "10", 1.0, 0.0, [], [0]];
$names = [];
foreach ($vals as $v) $names[] = var_export($v, true);
foreach ($vals as $i => $a) {
    $row = "";
    foreach ($vals as $j => $b) {
        $row .= ($a == $b ? "1" : "0");
    }
    echo str_pad(str_replace("\n", "", $names[$i]), 12), $row, "\n";
}
echo "---\n";
foreach ($vals as $i => $a) {
    $row = "";
    foreach ($vals as $j => $b) {
        $c = $a <=> $b;
        $row .= ($c < 0 ? "<" : ($c > 0 ? ">" : "="));
    }
    echo str_pad(str_replace("\n", "", $names[$i]), 12), $row, "\n";
}
echo "---\n";
foreach ($vals as $i => $a) {
    echo str_pad(str_replace("\n", "", $names[$i]), 12), $a ? "T" : "F", " ";
    var_dump(is_numeric($a));
}
var_dump((int)"9999999999999999999", (float)"1e500", 0.1 + 0.7, 1e-7, -1.5e-10, 1.5e20, 255 == "0xFF", "abc" == 0, null == false, [] == false, "1" == "01", "10" == "1e1", 100 == "1e2");
var_dump(1 <=> 2, [1, 2, 3] <=> [1, 2, 4], "Z" < "a", 1.5 > 1, true > false, null < 1);
var_dump(intval("42abc"), intval("ff", 16), floatval("1.5e3abc"), strval(1.50), boolval("0"), boolval([0]));
var_dump(is_int(5), is_float(5.0), is_string(""), is_bool(false), is_array([]), is_null(null), is_callable(fn() => 1));
var_dump(0.1 + 0.2 == 0.3, abs((0.1 + 0.2) - 0.3) < PHP_FLOAT_EPSILON, 7.0 / 2, 6.0 / 2, 10 % 3.5, -2 ** 2, (-2) ** 2, 2 ** 3 ** 2);
var_dump(PHP_INT_MAX + 1 == PHP_INT_MAX + 1.0, PHP_INT_MAX * 2, -PHP_INT_MAX - 2, 9223372036854775807 + 0, 0.1 * 3);
var_dump((int)"-9999999999999999999", (int)"1e30", (int)"1.9e3", (int)1e30, (int)"  12  ", intval("99999999999999999999abc"), (int)-1.5e19);
