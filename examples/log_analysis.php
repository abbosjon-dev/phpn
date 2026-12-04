<?php
// Server log analysis: files, regex, dates, JSON, UTF-8
$log = <<<LOG
2024-03-15 09:12:01 INFO  user=ali    GET /api/products 200 12ms
2024-03-15 09:12:07 ERROR user=vali   POST /api/order 500 340ms
2024-03-15 10:01:44 INFO  user=ali    GET /api/cart 200 8ms
2024-03-16 11:20:13 WARN  user=dilnoza GET /api/products 429 2ms
2024-03-16 11:21:55 INFO  user=vali   GET /api/products 200 15ms
LOG;
$file = sys_get_temp_dir() . '/server.log';
file_put_contents($file, $log);

$re = '/^(?<date>\S+) (?<time>\S+) (?<level>\w+)\s+user=(?<user>\w+)\s+(?<method>\w+) (?<path>\S+) (?<code>\d+) (?<ms>\d+)ms$/m';
preg_match_all($re, file_get_contents($file), $m, PREG_SET_ORDER);

$days = [];
foreach ($m as $q) {
    $day = date('d M (D)', strtotime($q['date']));
    $days[$day][] = $q;
}
foreach ($days as $day => $rows) {
    $avg = array_sum(array_column($rows, 'ms')) / count($rows);
    printf("%s  %d requests, average %.1f ms\n", $day, count($rows), $avg);
}

$errors = array_filter($m, fn($q) => $q['code'] >= 400);
echo "Errors: ", implode(", ", array_map(fn($q) => "{$q['user']}→{$q['code']}", $errors)), "\n";

$report = ['total' => count($m), 'users' => array_count_values(array_column($m, 'user'))];
$json = json_encode($report, JSON_UNESCAPED_UNICODE);
echo $json, "\n";
echo "Read back: ", json_decode($json)->users->ali, " requests (ali)\n";
echo "SHA-256: ", substr(hash('sha256', $json), 0, 16), "…\n";
echo mb_strtoupper("Report ready: naïve café ✓"), " (", mb_strlen("naïve café"), " characters)\n";
unlink($file);
