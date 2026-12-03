<?php
// Server loglarini tahlil qilish: fayllar, regex, sana, JSON, UTF-8
$log = <<<LOG
2024-03-15 09:12:01 INFO  user=ali    GET /api/mahsulotlar 200 12ms
2024-03-15 09:12:07 ERROR user=vali   POST /api/buyurtma 500 340ms
2024-03-15 10:01:44 INFO  user=ali    GET /api/savat 200 8ms
2024-03-16 11:20:13 WARN  user=dilnoza GET /api/mahsulotlar 429 2ms
2024-03-16 11:21:55 INFO  user=vali   GET /api/mahsulotlar 200 15ms
LOG;
$fayl = sys_get_temp_dir() . '/server.log';
file_put_contents($fayl, $log);

$re = '/^(?<sana>\S+) (?<vaqt>\S+) (?<daraja>\w+)\s+user=(?<user>\w+)\s+(?<usul>\w+) (?<yol>\S+) (?<kod>\d+) (?<ms>\d+)ms$/m';
preg_match_all($re, file_get_contents($fayl), $m, PREG_SET_ORDER);

$kunlar = [];
foreach ($m as $q) {
    $kun = date('d M (D)', strtotime($q['sana']));
    $kunlar[$kun][] = $q;
}
foreach ($kunlar as $kun => $qatorlar) {
    $ortacha = array_sum(array_column($qatorlar, 'ms')) / count($qatorlar);
    printf("%s  %d so'rov, o'rtacha %.1f ms\n", $kun, count($qatorlar), $ortacha);
}

$xatolar = array_filter($m, fn($q) => $q['kod'] >= 400);
echo "Xatolar: ", implode(", ", array_map(fn($q) => "{$q['user']}→{$q['kod']}", $xatolar)), "\n";

$hisobot = ['jami' => count($m), 'foydalanuvchilar' => array_count_values(array_column($m, 'user'))];
$json = json_encode($hisobot, JSON_UNESCAPED_UNICODE);
echo $json, "\n";
echo "Qayta o'qildi: ", json_decode($json)->foydalanuvchilar->ali, " ta so'rov (ali)\n";
echo "SHA-256: ", substr(hash('sha256', $json), 0, 16), "…\n";
echo mb_strtoupper("Hisobot tayyor: oʻzbekcha ✓"), " (", mb_strlen("oʻzbekcha"), " harf)\n";
unlink($fayl);
