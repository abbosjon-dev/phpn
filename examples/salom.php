<?php
// phpn bilan birinchi dastur: php examples/salom.php va bin/phpn run examples/salom.php bir xil ishlaydi

$ism = $argv[1] ?? "Dunyo";
echo "Salom, $ism!\n";

$mahsulotlar = [
    ['nom' => 'Non', 'narx' => 4000, 'soni' => 2],
    ['nom' => 'Sut', 'narx' => 12000, 'soni' => 1],
    ['nom' => 'Olma', 'narx' => 15000, 'soni' => 3],
];

$jami = array_sum(array_map(fn($m) => $m['narx'] * $m['soni'], $mahsulotlar));

foreach ($mahsulotlar as $m) {
    printf("%-6s %2d x %8s so'm\n", $m['nom'], $m['soni'], number_format($m['narx'], 0, '.', ' '));
}
echo str_repeat('-', 28), "\n";
printf("%-11s %11s so'm\n", 'Jami:', number_format($jami, 0, '.', ' '));
