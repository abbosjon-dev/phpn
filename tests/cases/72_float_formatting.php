<?php
// Float formatting and rounding: number_format, sprintf %f, round() and float-to-string conversion,
// around ties, carries, signs and the limits of exact integer formatting (the fast paths fall back to printf).
$values = [0.0, -0.0, 0.5, 1.5, 2.5, -2.5, 0.125, 0.375, 1.005, 2.675, 1.45, -1.45, 0.045, 1234.5678, -1234.5678,
    999.995, 9.995, 99999.999, 0.0001, 0.00049, -0.0004, 1e-7, 1.23e-10, 123456789.125, 9007199254740993.0,
    1e15, 1e15 + 0.3, 9.999999999999999e14, 1e16, 1.7976931348623157e308, 2.2250738585072014e-308, 5e-324,
    1 / 3, 2 / 3, 0.1 + 0.2, 100.0, 1e22, 1e23, 123456789012345678.0, -98765.4321, 3.14159265358979, 0.07, 1.15, 8.325];
foreach ($values as $v) {
    $row = [];
    foreach ([0, 1, 2, 3, 6] as $d) {
        $row[] = number_format($v, $d);
    }
    $row[] = number_format($v, 2, ',', '.');
    $row[] = number_format($v, 3, '', ' ');
    $row[] = sprintf('%f|%.0f|%.1f|%.2f|%.3f|%+.4f|%10.2f|%-12.5f|%012.3f|%.15f|%.19f', $v, $v, $v, $v, $v, $v, $v, $v, $v, $v, $v);
    $row[] = round($v) . '/' . round($v, 1) . '/' . round($v, 2) . '/' . round($v, 3) . '/' . round($v, -1) . '/' . round($v, -3);
    $row[] = (string)$v;
    $row[] = json_encode($v);
    $row[] = var_export($v, true);
    echo implode(' | ', $row), "\n";
}

// many generated values: integers + fractions with few decimals, the common case for prices
$h = 0;
for ($i = 0; $i < 4000; $i++) {
    $v = $i * 1.37 + 0.5 + ($i % 7) / 8;
    $w = -$v / 9;
    $s = number_format($v, 2) . number_format($w, 3) . sprintf('%.3f%.2f%.6f', $v, $w, $v * 1e-5)
        . round($v, 2) . round($w, 4) . $v . $w . json_encode([$v, $w, $v / 1e9]);
    $h = crc32($h . $s);
}
echo "hash=$h\n";
var_dump(0.1 + 0.7, 1e100, -1.5e-9, 4.35 * 100, round(4.35 * 100), round(-0.5), round(1.955, 2), round(5.045, 2), round(5.055, 2));
echo number_format(1234567.891), ' ', number_format(0.5), ' ', number_format(-0.4), ' ', number_format(1.5e20, 2), "\n";
printf("[%5.1f] [%-7.2f] [%07.2f] [%+d] [%.2e] [%g]\n", 3.14159, 2.5, -1.25, 5, 12345.678, 0.00001234);
