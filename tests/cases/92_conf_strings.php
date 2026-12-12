<?php
// php-src conformance: string functions ported from ext/standard
var_dump(strip_tags('<p>Hello <b>World</b><br/> <!-- c --> <?php echo 1; ?> x</p>'));
var_dump(strip_tags('<a href="x>y">link</a><i>it</i>', '<a>'));
var_dump(strip_tags('<a href="x">link</a><i>it</i><B>b</B>', ['i', 'b']));
var_dump(strip_tags('1 < 2 and 3 > 2 <script>alert(1)</script>'));
var_dump(similar_text('World', 'Word', $p), round($p, 4));
var_dump(similar_text('', '', $p), $p);
var_dump(strrchr('a/b/c', '/'), strrchr('abc', 'z'));
var_dump(substr_count('hello hello hello', 'hello', 1), substr_count('abcabc', 'abc', -3));
var_dump(substr_count('abcabcabc', 'abc', 2, 5), substr_count('abcabc', 'abc', -6, -1));
foreach ([[7, null], [0, 9], [-8, null]] as [$o, $l]) {
    try { substr_count('abcabc', 'a', $o, $l); } catch (ValueError $e) { echo $e->getMessage(), "\n"; }
}
try { substr_count('abc', ''); } catch (ValueError $e) { echo $e->getMessage(), "\n"; }
var_dump(str_split(''));
var_dump(count_chars('abracadabra', 3), count_chars('abc', 4) === implode('', array_map('chr', array_diff(range(0, 255), [97, 98, 99]))));
var_dump(convert_uudecode(convert_uuencode('test string')));
var_dump(count(get_html_translation_table(HTML_ENTITIES)), get_html_translation_table(HTML_SPECIALCHARS));
parse_str('a[]=1&a[]=2&b[x][y]=3&c.d=4&e+f=5&g[=6', $out);
var_dump($out);
var_dump(ini_parse_quantity('1K'), ini_parse_quantity('0x10M'), ini_parse_quantity('2g'));
var_dump(preg_filter('/\d/', '#', ['a1', 'b', 'c2']));
$s = str_shuffle('aabbcc'); // random-ok: only the length and the letters are printed
var_dump(strlen($s), count_chars($s, 3));
