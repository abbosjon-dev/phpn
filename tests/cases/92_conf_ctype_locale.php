<?php
// php-src conformance: ctype_* semantics (ints -128..255, deprecation of non-strings) and the C locale
foreach (['abc', '123', ' ', "\t", 'A1', '', 'ÿ'] as $s) {
    echo json_encode($s), ': ', (int)ctype_alpha($s), (int)ctype_digit($s), (int)ctype_space($s), (int)ctype_alnum($s),
        (int)ctype_upper($s), (int)ctype_lower($s), (int)ctype_punct($s), (int)ctype_xdigit($s), (int)ctype_print($s),
        (int)ctype_graph($s), (int)ctype_cntrl($s), "\n";
}
foreach ([65, 48, 32, -1, 256, 300, -129] as $i) {
    echo $i, ': ', (int)@ctype_alpha($i), (int)@ctype_digit($i), (int)@ctype_space($i), "\n";
}
var_dump(ctype_digit(53));
var_dump(setlocale(LC_ALL, 'C'), setlocale(LC_CTYPE, '0'), setlocale(LC_ALL, ['nonexistent_LOCALE', 'C']));
$l = localeconv();
var_dump($l['decimal_point'], $l['thousands_sep'], $l['grouping']);
