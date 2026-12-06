<?php
// number and string formatting: sprintf, number_format, str_pad, interpolation, htmlspecialchars, foreach over rows
$rows = [];
for ($i = 0; $i < 60000; $i++) {
    $rows[] = ['id' => $i, 'name' => "user<$i>", 'price' => $i * 1.37 + 0.5, 'qty' => $i % 17, 'tag' => $i % 2 ? 'a&b' : 'c"d'];
}
$len = 0;
$crc = 0;
for ($round = 0; $round < 3; $round++) {
    $html = '';
    foreach ($rows as $r) {
        $total = $r['price'] * $r['qty'];
        $html .= '<tr><td>' . str_pad((string)$r['id'], 6, '0', STR_PAD_LEFT) . '</td><td>'
            . htmlspecialchars($r['name']) . '</td><td>' . number_format($r['price'], 2) . '</td>'
            . "<td>{$r['qty']}</td><td>" . sprintf('%10.3f|%-8s|%x', $total, $r['tag'], $r['id']) . "</td></tr>\n";
    }
    $len += strlen($html);
    $crc ^= crc32($html);
}
$csv = [];
foreach ($rows as $r) {
    $csv[] = implode(';', [$r['id'], $r['name'], $r['price'], $r['qty'] / 3]);
}
$s = implode("\n", $csv);
echo "format: len=$len crc=$crc csv=" . strlen($s) . ' ' . md5($s) . "\n";
