<?php
// String builders (implode, str_replace, sprintf, json, preg_*, .=) at every length around the
// allocator's size classes: growth, in-place appends and shared buffers must never lose bytes.
$out = [];
for ($n = 0; $n < 320; $n++) {
    $words = [];
    for ($i = 0; $i <= $n % 37; $i++) {
        $words[] = str_repeat(chr(97 + $i % 26), ($n * 7 + $i * 3) % 41);
    }
    $s = implode(', ', $words);
    $r = str_replace(['a', ', '], ['AB', ';'], $s);
    $f = sprintf('%05d|%-8s|%s|%x|%.3f', $n, substr($s, 0, $n % 9), $s, $n * 977, $n / 7);
    $j = json_encode(['n' => $n, 'w' => $words, 's' => $s . "\"\\/\n\u{e9}", 'f' => $n / 4]);
    $back = json_decode($j, true);
    $p = preg_replace('/([a-c]+)/', '<$1>', $s);
    $c = preg_replace_callback('/\w+/', fn ($m) => strlen($m[0]) . strtoupper($m[0]), $s);
    $t = '';
    foreach ($words as $k => $w) {
        $t .= $k . ':' . $w . '|';
        $t .= $t === '' ? '' : substr($t, 0, $k % 5);
    }
    $u = $s;
    $u .= $u . $n;
    $out[] = md5($s) . md5($r) . md5($f) . md5($j) . md5($p) . md5($c) . md5($t) . md5($u)
        . ($back['s'] === $s . "\"\\/\n\u{e9}" ? 'y' : 'n') . strlen($t);
}
echo md5(implode("\n", $out)), "\n";
echo $out[0], "\n", $out[100], "\n", $out[319], "\n";
$big = '';
for ($i = 0; $i < 5000; $i++) {
    $big .= sprintf('%d-%s;', $i, str_repeat('x', $i % 13));
}
echo strlen($big), ' ', md5($big), ' ', md5(str_replace('x', 'yz', $big)), ' ', md5(implode('', explode(';', $big))), "\n";
echo md5(json_encode(explode(';', $big))), ' ', md5(preg_replace('/\d+/', '#', $big)), "\n";
