<?php
// edge cases of the string and regex fast paths (case mapping, str_replace, explode, implode, preg_*)

// strtoupper / strtolower: ASCII only, every byte, all lengths around the 8-byte steps
$all = '';
for ($i = 0; $i < 256; $i++) $all .= chr($i);
echo md5(strtoupper($all)), ' ', md5(strtolower($all)), "\n";
for ($n = 0; $n < 20; $n++) {
    $s = substr('abcXYZ09@[`{~' . "\xC3\xA9\x80\xFF" . 'zZaA', 0, $n);
    echo bin2hex(strtoupper($s)), ' ', bin2hex(strtolower($s)), "\n";
}
$u = 'ALREADY UPPER 123';
var_dump(strtoupper($u) === $u, strtolower('already lower') === 'already lower');
$big = str_repeat('Hello World ', 50000);
echo strlen(strtoupper($big)), ' ', md5(strtolower($big)), ' ', substr_count(strtoupper($big), 'HELLO'), "\n";

// str_replace: empty search, longer search, overlapping, growing and shrinking, many matches, arrays
var_dump(str_replace('', 'x', 'abc'));
var_dump(str_replace('abcd', 'x', 'abc'));
var_dump(str_replace('aa', 'b', 'aaaaa'));
var_dump(str_replace('a', 'xyz', 'banana'));
var_dump(str_replace('ana', '', 'banana'));
var_dump(str_replace(['a', 'b'], ['b', 'c'], 'ab'));
var_dump(str_replace(['a', 'b'], 'z', ['k1' => 'abc', 5 => 'bcd']));
$many = str_repeat('x,', 100000);
$r = str_replace(',', ';;', $many);
echo strlen($r), ' ', md5($r), "\n";
$r = str_replace('x,', '', $many);
var_dump($r);

// explode: one-byte and longer separators, limits, empty pieces, big inputs
var_dump(explode(',', ''));
var_dump(explode(',', ','));
var_dump(explode(',', 'a,,b,'));
var_dump(explode(',', 'a,b,c', 2));
var_dump(explode(',', 'a,b,c', -1));
var_dump(explode(',', 'a,b,c', 0));
var_dump(explode('::', 'a::b:::c'));
var_dump(explode("\0", "a\0b"));
$parts = explode(',', $many);
echo count($parts), ' ', $parts[0], ' ', var_export(end($parts), true), "\n";

// implode: ints, floats, bools, nulls, nested strings, one element, empty
var_dump(implode(',', []));
var_dump(implode(',', ['only']));
var_dump(implode(',', [7]));
var_dump(implode(', ', [1, -2, PHP_INT_MAX, PHP_INT_MIN, 0]));
var_dump(implode('-', [1.5, true, false, null, 'x', 2]));
var_dump(implode(['a', 'b']));
var_dump(implode('', ['', '', '']));
$nums = range(1, 50000);
echo md5(implode('|', $nums)), ' ', strlen(implode('', $nums)), "\n";

// preg_*: named groups, PATTERN_ORDER / SET_ORDER, callbacks, re-entrant callbacks, empty matches, UTF-8
preg_match_all('/(?<y>\d{4})-(?<m>\d\d)?/', '2024-01 2025- 2026-12', $m);
print_r($m);
preg_match_all('/(?<y>\d{4})-(?<m>\d\d)?/', '2024-01 2025- 2026-12', $m, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL);
var_dump($m);
preg_match_all('/(a)(b)?(c)(d)(e)(f)(g)(h)(i)(j)(k)(l)(m)(n)(o)(p)(q)(r)/', 'abcdefghijklmnopqr acdefghijklmnopqr', $m);
echo count($m), ' ', json_encode($m[2]), ' ', $m[18][1], "\n";
var_dump(preg_match_all('/x*/', 'axbxx', $m), $m);
var_dump(preg_match_all('/\p{Lu}/u', 'ÄbÖc', $m), $m);
echo preg_replace('/(\w+) (\w+)/', '$2 ${1}!\\\\', 'hello world, foo bar'), "\n";
echo preg_replace('/a|/', '-', 'banana'), "\n";
echo preg_replace('/é/u', 'e', 'café é'), "\n";
echo preg_replace(['/a/', '/b/'], ['b', 'c'], 'ab'), "\n";
echo preg_replace_callback('/\d+/', function ($x) {
    // the same pattern again inside the callback
    return '[' . preg_replace_callback('/\d+/', fn ($y) => $y[0] * 2, $x[0] . ' ' . $x[0]) . ']';
}, 'a1 b22 c333'), "\n";
echo preg_replace_callback('/(?<w>[a-z])(?<d>\d)?/', fn ($x) => json_encode($x), 'a1b'), "\n";
for ($i = 0; $i < 3; $i++) echo preg_replace('/o/', '0', "foo$i"), preg_replace('/(z)/', 'Z', 'nothing'), "\n";
var_dump(preg_split('//', 'abc', -1, PREG_SPLIT_NO_EMPTY));
var_dump(preg_split('/(-)/', 'a-b--c', -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_OFFSET_CAPTURE));
var_dump(preg_split('/\s*/', ' a b ', 2));
$long = str_repeat('word ', 30000);
echo count(preg_split('/\s+/', $long)), ' ', strlen(preg_replace('/w(o)rd/', '$1', $long)), ' ', preg_match_all('/\bw/', $long), "\n";
