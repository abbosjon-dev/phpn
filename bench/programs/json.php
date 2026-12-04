<?php
// json_encode / json_decode round trips
$records = [];
for ($i = 0; $i < 20000; $i++) {
    $records[] = [
        'id' => $i,
        'name' => "user $i",
        'email' => "user$i@example.com",
        'active' => $i % 2 === 0,
        'score' => $i * 1.5,
        'tags' => ['a' . ($i % 5), 'b' . ($i % 7)],
        'meta' => ['created' => 1700000000 + $i, 'note' => null],
    ];
}
$total = 0;
$len = 0;
for ($round = 0; $round < 5; $round++) {
    $json = json_encode($records);
    $len += strlen($json);
    $back = json_decode($json, true);
    foreach ($back as $r) {
        $total += $r['id'] + count($r['tags']) + ($r['active'] ? 1 : 0);
    }
    $obj = json_decode($json);
    $total += $obj[$round * 100]->meta->created;
}
echo "json: len=$len total=$total crc=" . crc32(json_encode(array_slice($records, 0, 50), JSON_PRETTY_PRINT)) . "\n";
