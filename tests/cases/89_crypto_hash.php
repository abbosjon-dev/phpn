<?php
// SHA-384 / SHA-512 in hash() and hash_hmac() (crypto_auth is HMAC-SHA-512-256): FIPS 180 and RFC 4231 vectors,
// keys longer than the 128-byte block, every message length across the block boundary.

foreach (['', 'abc', 'abcdefghbcdefghicdefghijdefghijkefghijklfghijklmghijklmnhijklmnoijklmnopjklmnopqklmnopqrlmnopqrsmnopqrstnopqrstu'] as $m) {
    echo hash('sha384', $m), "\n", hash('sha512', $m), "\n";
}
echo bin2hex(hash('sha512', 'raw', true)) === hash('sha512', 'raw') ? "raw ok\n" : "raw differs\n";
// RFC 4231 test cases 1, 2, 6 (a key longer than the block)
$cases = [[str_repeat("\x0b", 20), 'Hi There'], ['Jefe', 'what do ya want for nothing?'],
    [str_repeat("\xaa", 131), 'Test Using Larger Than Block-Size Key - Hash Key First']];
foreach ($cases as [$key, $data]) {
    echo hash_hmac('sha384', $data, $key), "\n", hash_hmac('sha512', $data, $key), "\n";
}
$all = '';
for ($len = 100; $len <= 260; $len++) {
    $m = str_repeat('x', $len);
    $all .= hash('sha512', $m) . hash('sha384', $m) . hash_hmac('sha512', $m, substr($m, 0, $len - 90)) . hash_hmac('sha384', $m, $m);
}
echo hash('sha256', $all), "\n";
