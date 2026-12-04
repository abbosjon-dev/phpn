<?php
// string building, concatenation and common string functions
$s = '';
for ($i = 0; $i < 600000; $i++) {
    $s .= 'item' . $i . ',';
}
$parts = explode(',', $s);
$total = 0;
foreach ($parts as $p) {
    $total += strlen(strtoupper($p));
}
$r = str_replace('item', 'x', $s);
$words = [];
for ($i = 0; $i < 200000; $i++) {
    $words[] = sprintf('%05d-%s', $i % 1000, substr(md5((string)$i), 0, 6));
}
$joined = implode(' ', $words);
echo 'strings: len=' . strlen($s) . ' total=' . $total . ' r=' . strlen($r)
    . ' crc=' . crc32($joined) . ' pos=' . strpos($joined, '00999-') . "\n";
