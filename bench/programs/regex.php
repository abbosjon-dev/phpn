<?php
// regular expressions: preg_match, preg_match_all, preg_replace, preg_split
$lines = [];
for ($i = 0; $i < 120000; $i++) {
    $lines[] = sprintf('2024-%02d-%02d user%d@example%d.com GET /api/v%d/items/%d?q=%s 200 %dms',
        $i % 12 + 1, $i % 28 + 1, $i, $i % 7, $i % 3 + 1, $i * 7, dechex($i * 31), $i % 997);
}
$log = implode("\n", $lines);
$emails = preg_match_all('/[a-z0-9]+@[a-z0-9]+\.com/', $log, $m);
$dates = 0;
$ms = 0;
foreach ($lines as $l) {
    if (preg_match('/^(\d{4})-(\d{2})-(\d{2}) .* (\d+)ms$/', $l, $mm)) {
        $dates += (int)$mm[2];
        $ms += (int)$mm[4];
    }
}
$r = preg_replace('/\/v(\d)\//', '/version-$1/', $log);
$tokens = count(preg_split('/[\s\/?=]+/', $log));
$cb = preg_replace_callback('/\d+ms/', fn ($x) => strlen($x[0]) . 'x', $log);
echo "regex: emails=$emails dates=$dates ms=$ms r=" . strlen($r) . " tokens=$tokens cb=" . crc32($cb) . "\n";
