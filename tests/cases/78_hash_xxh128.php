<?php
// hash('xxh128') for every input-length class of XXH3 (0, 1-3, 4-8, 9-16, 17-128, 129-240, long)
$src = '';
for ($i = 0; $i < 2100; $i++) {
    $src .= chr(($i * 131 + 7) % 256);
}
$lens = [0, 1, 2, 3, 4, 5, 8, 9, 12, 16, 17, 31, 32, 33, 64, 65, 96, 97, 127, 128, 129, 159, 160, 161, 192, 239, 240, 241,
    255, 256, 257, 511, 1023, 1024, 1025, 1088, 1089, 2048, 2100];
$all = [];
foreach ($lens as $n) {
    $h = hash('xxh128', substr($src, 0, $n));
    $all[] = $h;
    echo $n, ' ', $h, "\n";
}
echo hash('xxh128', 'Hello {{ name }}!'), "\n";
echo strlen(hash('xxh128', 'abc', true)), "\n";
echo in_array('xxh128', hash_algos(), true) ? 'listed' : 'missing', "\n";
echo count(array_unique($all)), "\n";
