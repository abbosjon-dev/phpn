<?php

// Standard library functions added after real programs needed them (compared against PHP).

class ArrayObjectLike implements Countable
{
    public function count(): int
    {
        return 0;
    }
}

echo "-- strspn / strcspn / strpbrk\n";
var_dump(strspn("42 is the answer", "1234567890"), strspn("foo", "o", 1, 2), strspn("abc", "", 0), strspn("abc", "abc", 5));
var_dump(strcspn("abcd", "cd"), strcspn("hello", "l", -4, 2), strcspn("abc", ""), strcspn("", "x"), strcspn("abcdef", "f", 1, -1));
var_dump(strpbrk("This is a test", "st"), strpbrk("abc", "xyz"));

echo "-- hash_equals\n";
var_dump(hash_equals("secret", "secret"), hash_equals("secret", "secreT"), hash_equals("a", "ab"), hash_equals(hash('sha256', 'x'), hash('sha256', 'x')));
try {
    hash_equals(123, "123");
} catch (TypeError $e) {
    echo $e->getMessage(), "\n";
}
var_dump(array_map('hash_equals', ['a', 'b'], ['a', 'c']), function_exists('hash_equals'));

echo "-- htmlspecialchars flags\n";
$s = "<a href='x'>Tom & \"Jerry\" &amp; &#39; &bogus; &copy;</a>";
foreach ([ENT_QUOTES, ENT_COMPAT, ENT_NOQUOTES, ENT_QUOTES | ENT_HTML5, ENT_QUOTES | ENT_XML1, ENT_QUOTES | ENT_XHTML, ENT_HTML401] as $f) {
    var_dump(htmlspecialchars($s, $f), htmlspecialchars($s, $f, 'UTF-8', false));
}
var_dump(htmlspecialchars($s));
$bad = "ok \x80 \xC3\x28 \xE2\x82 end \xF0\x9F\x98\x80";
var_dump(htmlspecialchars($bad), htmlspecialchars($bad, ENT_QUOTES), htmlspecialchars($bad, ENT_QUOTES | ENT_SUBSTITUTE),
    htmlspecialchars($bad, ENT_QUOTES | ENT_IGNORE));
$ctl = "a\x01b\x7Fc\u{FFFE}d\u{85}e\x0Cf";
foreach ([ENT_HTML401, ENT_HTML5, ENT_XML1, ENT_XHTML] as $doc) {
    var_dump(bin2hex(htmlspecialchars($ctl, ENT_QUOTES | ENT_DISALLOWED | $doc)));
}
var_dump(htmlspecialchars("&#x1F600; &#0; &#1114112; &lt; &nbsp; &apos; &comma;", ENT_QUOTES | ENT_HTML5, 'UTF-8', false));
var_dump(htmlspecialchars("&apos; &nbsp; &comma;", ENT_QUOTES | ENT_XML1, 'UTF-8', false));
var_dump(htmlspecialchars("&apos; &nbsp;", ENT_QUOTES | ENT_XHTML, 'UTF-8', false));

echo "-- htmlentities\n";
$u = "café € ✓ ∑ Ω « » — 𝔄 ≂̸ a,b.(c) <b>\"'\t\n";
foreach ([ENT_QUOTES, ENT_QUOTES | ENT_HTML5, ENT_QUOTES | ENT_XML1, ENT_QUOTES | ENT_XHTML, ENT_NOQUOTES] as $f) {
    var_dump(htmlentities($u, $f));
}
var_dump(htmlentities($u), htmlentities("x\xFFy"), htmlentities("x\xFFy", ENT_QUOTES | ENT_SUBSTITUTE), htmlentities("&eacute; &amp;", ENT_QUOTES, 'UTF-8', false));

echo "-- html_entity_decode / htmlspecialchars_decode\n";
$e = "&eacute;&euro;&hellip;&#39;&#x27;&quot;&apos;&comma;&NotEqualTilde;&nbsp;&#65;&#x41;&#0;&#128;&#xD800;&#1114112;&bogus;&amp;lt;&lt&#9;&#13;";
foreach ([ENT_QUOTES, ENT_COMPAT, ENT_NOQUOTES, ENT_QUOTES | ENT_HTML5, ENT_QUOTES | ENT_XML1, ENT_QUOTES | ENT_XHTML, ENT_HTML5] as $f) {
    var_dump(bin2hex(html_entity_decode($e, $f)));
    var_dump(htmlspecialchars_decode($e, $f));
}
var_dump(html_entity_decode($e), htmlspecialchars_decode("&lt;p&gt;a &amp;amp; b&lt;/p&gt; &quot;x&quot; &#039;y&#039;"));
var_dump(html_entity_decode(htmlentities($u, ENT_QUOTES | ENT_HTML5), ENT_QUOTES | ENT_HTML5) === $u);

echo "-- strings\n";
var_dump(strripos("abcABCabc", "B"), strripos("abcABCabc", "b", -3), strrpos("hello hello", "l", 4), strrpos("hello", "l", -3), strrpos("abc", "x", 1));
var_dump(substr_replace("Hello World", "PHP", 6, 5), substr_replace("Hello", "J", 0, 1), substr_replace("abc", "X", -1), substr_replace("abc", "X", 1, 0),
    substr_replace(["aaa", "bbb"], "X", 1, 1), substr_replace(["aaa", "bbb"], ["1", "2"], [0, 1], [1, 2]));
var_dump(substr_compare("Hello", "ello", 1), substr_compare("Hello", "ELLO", 1, 4, true), substr_compare("abcde", "bc", 1, 2), substr_compare("abcde", "cd", 1, 2));
var_dump(stripslashes("O\\'Re\\\\illy\\0x"), addcslashes("foo[bar]\n\x01zap", 'A..Z\0..\37!@\177..\377'), addcslashes("zoo['.']", 'A..Z'));
var_dump(stripcslashes('a\tb\x41\101\n\\\\'), quotemeta("1+1=2? (yes) [ok] $5 ^.*"), chunk_split("abcdefg", 3, "|"), chunk_split("abcd", 2));
$tok = strtok("This is\tan example\nstring", " \n\t");
while ($tok !== false) {
    echo "[$tok]";
    $tok = strtok(" \n\t");
}
echo "\n";
var_dump(strtok("a,,b", ","), strtok(","), strtok(","), soundex("Robert"), soundex("Tymczak"), soundex("Pfister"), soundex(""));
vprintf("%s-%04d\n", ["x", 42]);
fprintf(STDOUT, "%s=%.2f\n", "pi", M_PI);
var_dump(utf8_encode("caf\xE9"), utf8_decode("café ✓"));
foreach ([["5.2", "5.10"], ["1.0rc1", "1.0"], ["1.0", "1.0.0"], ["1.0-dev", "1.0alpha"], ["1.0pl1", "1.0"], ["8.3.6", "8.3.10"], ["1.0.0-beta.2", "1.0.0-beta.10"], ["", "1"], ["1.0a", "1.0b"]] as [$a, $b]) {
    echo "$a vs $b: ", version_compare($a, $b), ' ', var_export(version_compare($a, $b, '>='), true), ' ', var_export(version_compare($a, $b, 'lt'), true), "\n";
}

echo "-- csv\n";
var_dump(str_getcsv('a,"b ""q"" c",,d e,"multi' . "\n" . 'line"'), str_getcsv("x;y;'z;w'", ";", "'"), str_getcsv(""));
$f = tmpfile();
fputcsv($f, ['id', 'name', 'note']);
fputcsv($f, [1, 'Ann "A"', "two\nlines"]);
fputcsv($f, [2, 'Bob Smith', 'a,b']);
fputcsv($f, [3, 'x;y', 'plain'], ';');
rewind($f);
echo stream_get_contents($f);
rewind($f);
while (($row = fgetcsv($f)) !== false) {
    echo json_encode($row), "\n";
}
fclose($f);

echo "-- arrays\n";
var_dump(array_replace([1, 2, 3], [1 => 'b'], [3 => 'd']), array_replace_recursive(['a' => [1, 2], 'b' => 1], ['a' => [1 => 'x'], 'c' => 3]));
var_dump(array_merge_recursive(['a' => 1, 'b' => ['x' => 1], 5], ['a' => 2, 'b' => ['x' => 2, 'y' => 3], 6]));
var_dump(array_change_key_case(['Aa' => 1, 'bB' => 2, 3 => 'c']), array_change_key_case(['Aa' => 1], CASE_UPPER));
var_dump(array_diff_assoc(['a' => 'green', 'b' => 'brown', 'c' => 'blue', 'red'], ['a' => 'green', 'yellow', 'red']),
    array_intersect_assoc(['a' => 'green', 'b' => 'brown', 'c' => 'blue', 'red'], ['a' => 'green', 'b' => 'yellow', 'blue', 'red']));
$ci = fn ($x, $y) => strcasecmp($x, $y);
var_dump(array_udiff(['A', 'b', 'C'], ['a', 'c'], $ci), array_uintersect(['A', 'b', 'C'], ['a', 'c'], $ci),
    array_diff_ukey(['a' => 1, 'B' => 2], ['b' => 0], $ci), array_intersect_ukey(['a' => 1, 'B' => 2], ['b' => 0], $ci));
$data = ['x' => ['y' => 1, 'z' => [2, 3]], 'w' => 4];
array_walk_recursive($data, function (&$v, $k) {
    $v = "$k:" . ($v * 10);
});
var_dump($data);
array_walk_recursive($data, function ($v, $k, $p) {
    echo "$p$k=$v ";
}, '>');
echo "\n";
$w = ['a' => 1, 'b' => 2];
array_walk($w, function (&$v, $k) {
    $v = $v * 100;
});
var_dump($w);
$n = ['img12.png', 'img10.png', 'IMG2.png', 'img1.png', 'img2.png'];
natsort($n);
var_dump($n);
natcasesort($n);
var_dump($n);
$s = ['b10', 'a2', 'B1', 'a10'];
sort($s, SORT_NATURAL | SORT_FLAG_CASE);
var_dump($s);
$s = ['10', '9', '2', '1'];
sort($s, SORT_STRING);
var_dump($s);
rsort($s, SORT_NUMERIC);
var_dump($s);
$k = ['b' => 1, 'B' => 2, 'a' => 3];
ksort($k, SORT_STRING | SORT_FLAG_CASE);
var_dump($k);
var_dump(is_countable([1]), is_countable(new ArrayObjectLike()), is_countable('x'), is_iterable([1]), is_iterable((fn () => yield 1)()), is_iterable(1),
    is_scalar(1.5), is_scalar(null), is_scalar([]), is_scalar('s'));

echo "-- internal pointer\n";
$a = [1, 2, 3];
var_dump(current($a), next($a), key($a), next($a), next($a), key($a), current($a), reset($a), end($a), prev($a), prev($a), prev($a), current($a));
$h = ['x' => 'X', 'y' => 'Y', 'z' => 'Z'];
next($h);
$copy = $h;
next($copy);
var_dump(key($h), key($copy), current($h), pos($h));
unset($h['y']);
var_dump(current($h), key($h));
$h['w'] = 'W';
$empty = [];
var_dump(end($h), key($h), reset($h), end($empty), current([]), key([]));
$parts = explode(',', 'a,b,c');
var_dump(end($parts), reset($parts));
while (($v = current($parts)) !== false) {
    echo key($parts), '=', $v, ' ';
    next($parts);
}
echo "\n";
$t = '42';
settype($t, 'int');
var_dump($t);
settype($t, 'array');
var_dump($t);
settype($t, 'bool');
var_dump($t);
$t = 3.7;
settype($t, 'string');
var_dump($t);

echo "-- math\n";
foreach (['sinh', 'cosh', 'tanh', 'asinh', 'atanh', 'log1p', 'expm1'] as $fn) {
    printf("%s %.10f\n", $fn, $fn(0.5));
}
printf("acosh %.10f\n", acosh(1.5));
var_dump(fdiv(1, 0), fdiv(-1, 0), is_nan(fdiv(0, 0)), fdiv(10, 4), getrandmax(), doubleval("1.5"), M_PI_2, M_SQRT1_2, M_LN2, PHP_VERSION_ID >= 80000);
$r = lcg_value(); // random-ok: range check below
var_dump($r >= 0 && $r < 1);

echo "-- mb_*\n";
var_dump(mb_stripos("Привет МИР мир", "мир"), mb_strrpos("abc абв abc абв", "абв"), mb_strripos("ÄbcäBC", "bc"), mb_strrpos("ab", "x"),
    mb_strrpos("абвабв", "б", -2), mb_strrpos("абвабв", "б", 2));
var_dump(mb_strstr("user@пример.uz", "@"), mb_strstr("user@пример.uz", "@", true), mb_ord("Ж"), mb_ord("a"), mb_chr(0x416), mb_chr(128512), mb_chr(0xD800));
var_dump(mb_strwidth("abc日本語"), mb_strimwidth("Hello World", 0, 8, "..."), mb_strimwidth("日本語のテキスト", 0, 9, "…"), mb_strimwidth("short", 0, 10, "..."));
var_dump(mb_check_encoding("café"), mb_check_encoding("caf\xE9"), mb_check_encoding("abc", "ASCII"), mb_check_encoding("é", "ASCII"),
    mb_detect_encoding("abc"), mb_detect_encoding("café"), mb_detect_encoding("caf\xE9", "UTF-8, ISO-8859-1"), mb_detect_encoding("caf\xE9", "UTF-8"));
var_dump(mb_convert_encoding("café", "ISO-8859-1", "UTF-8") === "caf\xE9", mb_convert_encoding("caf\xE9", "UTF-8", "ISO-8859-1"), mb_convert_encoding("naïve", "ASCII"));

echo "-- classes\n";
interface Shape
{
}
class Base0
{
}
class Square extends Base0 implements Shape, JsonSerializable
{
    public function area(): int
    {
        return 4;
    }

    public function jsonSerialize(): mixed
    {
        return [];
    }

    private function secret(): void
    {
    }
}
enum Suit
{
    case Hearts;
}
trait Greets
{
}
$impl = class_implements(new Square());
ksort($impl);
var_dump($impl, class_parents('Square'), enum_exists('Suit'), enum_exists('Square'), trait_exists('Greets'), trait_exists('Square'),
    class_exists('Greets'), get_class_methods('Square'), strlen(spl_object_hash(new Square())));

echo "-- date\n";
date_default_timezone_set('UTC');
var_dump(cal_days_in_month(CAL_GREGORIAN, 2, 2024), cal_days_in_month(CAL_GREGORIAN, 2, 2023), cal_days_in_month(CAL_GREGORIAN, 12, 2023));
var_dump(gmmktime(12, 30, 0, 6, 15, 2023), gmmktime(0, 0, 0, 13, 1, 2023), gmmktime(0, 0, 0, 1, 0, 2024), gmmktime(0, 0, 0, 2, 29, 1900));
$ts = 1700000000;
var_dump(getdate($ts), localtime($ts), localtime($ts, true), idate('Y', $ts), idate('m', $ts), idate('z', $ts), idate('U', $ts), idate('B', $ts));

echo "-- files\n";
$tmp = sys_get_temp_dir() . '/phpn_gaps_' . getmypid() . '.txt';
file_put_contents($tmp, "hello\nworld\n");
var_dump(md5_file($tmp), sha1_file($tmp), hash_file('sha256', $tmp), hash_file('crc32b', $tmp), in_array('sha256', hash_algos(), true));
$n = readfile($tmp);
var_dump($n, stat($tmp)['size'], stat($tmp)[7], filesize($tmp), fileperms($tmp) & 0x8000 ? 'file' : 'other', is_link($tmp));
$fp = fopen($tmp, 'r');
var_dump(fstat($fp)['size'], flock($fp, LOCK_SH), flock($fp, LOCK_UN));
fclose($fp);
clearstatcache();
var_dump(is_writeable($tmp));
$fp = fopen($tmp, 'a');
fputs($fp, "more\n");
fclose($fp);
var_dump(file_get_contents($tmp));
unlink($tmp);

echo "-- system\n";
var_dump(php_sapi_name(), is_string(phpversion()), phpversion('nonexistent_ext'), error_reporting() > 0, is_string(php_uname('s')), is_string(gethostname()));
var_dump(json_validate('{"a": [1, 2]}'), json_validate('{a: 1}'), json_validate('"x"'), json_last_error());

// preg_replace_callback_array
echo preg_replace_callback_array(['/\d+/' => fn($m) => $m[0] * 2, '/[aeiou]/' => fn($m) => strtoupper($m[0])], "abc 12 def 5"), "\n";
print_r(preg_replace_callback_array(['/x/' => fn($m) => 'y'], ['k' => 'axa', 'bx']));
