<?php
// memory_limit: ini_set()/ini_get(), garbage does not count, the fatal error past the limit (shutdown functions run)
var_dump(ini_set('memory_limit', '64M') !== false);
var_dump(ini_get('memory_limit'));
$s = str_repeat('x', 8 << 20);
echo strlen($s), "\n";
unset($s);
for ($i = 0; $i < 40; $i++) {
    $t = str_repeat(chr(65 + $i % 26), 4 << 20); // 160 MB in all, at most a few MB alive
}
echo strlen($t), " ", $t[0], "\n";
unset($t);
$parts = [];
for ($i = 0; $i < 200; $i++) {
    $parts[] = mb_convert_case(str_repeat("\u{0390}", 2000), MB_CASE_UPPER, 'UTF-8');
}
echo count($parts), " ", mb_strlen($parts[199]), "\n";
unset($parts);

$keep = str_repeat('k', 20 << 20);
var_dump(@ini_set('memory_limit', '8M'));
var_dump(ini_get('memory_limit'));
unset($keep);

var_dump(ini_set('memory_limit', '-1'));
function big(): int
{
    return strlen(str_repeat('z', 100 << 20));
}
echo big(), "\n";

var_dump(ini_set('memory_limit', '256M'));
register_shutdown_function(function () {
    echo "shutdown\n";
});
$a = [];
for ($i = 0; $i < 400; $i++) {
    $a[] = str_repeat('a', 1 << 20);
}
echo "not reached\n";
