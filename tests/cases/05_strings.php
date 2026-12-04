<?php
$s = "  Hello World  ";
var_dump(trim($s), ltrim($s), rtrim($s), trim("xxhixx", "x"), trim("abcHIcba", "a..c"));
echo strtoupper("abc"), strtolower("ABC"), ucfirst("hello"), lcfirst("HELLO"), " ", ucwords("hello big world"), "\n";
echo str_repeat("=-", 5), " ", strrev("abc"), " ", str_pad("5", 3, "0", STR_PAD_LEFT), " ", str_pad("x", 5, "ab", STR_PAD_BOTH), "|", str_pad("y", 4), "|\n";
echo substr("abcdef", 1, 3), " ", substr("abcdef", -2), " ", substr("abcdef", 2), " ", substr("abc", 1, -1), "|", substr("abc", 5), "|\n";
var_dump(strpos("hello", "l"), strpos("hello", "z"), strrpos("abcabc", "b"), stripos("HeLlo", "lo"));
var_dump(str_contains("hello", "llo"), str_starts_with("hello", "he"), str_ends_with("hello", "lo"));
echo str_replace("o", "0", "foo boo"), " ", str_replace(['a', 'b'], ['1', '2'], "aabbc"), " ", str_replace(['a', 'b'], 'X', "abc"), "\n";
echo json_encode(explode(",", "a,b,,c")), json_encode(explode(",", "a,b,c", 2)), json_encode(explode(",", "a,b,c", -1)), "\n";
echo implode(", ", ["apple", "pear"]), " ", implode(["a", "b"]), " ", join("-", [1, 2, 3]), "\n";
echo json_encode(str_split("abcdef", 4)), " ", ord("A"), " ", chr(97), " ", strcmp("a", "b"), strcmp("b", "a"), strcmp("a", "a"), "\n";
echo sprintf("%d|%5d|%-5d|%05d|%+d|%x|%X|%o|%b|%c|%%|%u", 42, 42, 42, -42, 5, 255, 255, 8, 5, 65, 3), "\n";
echo sprintf("%s|%10s|%-10s|%'*10s|%.2s", "abc", "abc", "abc", "abc", "abc"), "\n";
echo sprintf("%f|%.2f|%10.3f|%-10.1f|%e|%.2E|%g", 3.14159, 3.14159, 3.14159, 3.14159, 12345.678, 0.000123, 0.00001234), "\n";
echo sprintf('%2$s %1$s', 'world', 'hello'), "\n";
printf("%s is %d years old\n", "Ali", 25);
echo number_format(1234567.891), " ", number_format(1234567.891, 2), " ", number_format(1234567.891, 2, ',', ' '), " ", number_format(0.5), " ", number_format(-1234.567, 1), "\n";
echo round(3.14159, 2), " ", round(2.5), " ", round(-2.5), " ", round(1.005, 2), " ", round(1234.5678, -2), " ", floor(-3.5), " ", ceil(3.2), "\n";
echo abs(-5), " ", abs(-5.5), " ", sqrt(16), " ", pow(2, 10), " ", pow(2, 0.5), " ", max(1, 2.5), " ", fmod(10, 3), " ", pi(), "\n";
$csv = "name,age\nAli,25\nVali,30";
foreach (explode("\n", $csv) as $i => $line) {
    [$name, $age] = explode(",", $line);
    echo str_pad($name, 6), "|", str_pad($age, 4, " ", STR_PAD_LEFT), "\n";
}
$big = "";
for ($i = 0; $i < 100000; $i++) { $big .= "x"; }
echo strlen($big), "\n";
$a = "abc"; $b = $a; $b .= "def"; $a .= "XYZ";
echo $a, " ", $b, "\n";
echo json_encode(["s" => "a/b \"q\" \n ü 😀", "f" => 1.0, "e" => [], "n" => null, "b" => false, "l" => [1, 2]]), "\n";
echo json_encode(["s" => "a/b ü"], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), "\n";
echo json_encode(['a' => 1, 'b' => [1, 2], 'c' => []], JSON_PRETTY_PRINT), "\n";
echo ucfirst(gettype(1)), gettype(1.5), gettype("s"), gettype(true), gettype(null), gettype([]), " ", get_debug_type(1.5), "\n";

// ctype_*
foreach (['123', '12a', '', 'abc', 'ABC', 'aBc', " \t\n", 'ff09', '!?.', 'a b'] as $s) {
    echo json_encode($s), ': ', implode(',', array_map(fn($f) => (int)$f($s), [
        'ctype_digit', 'ctype_alpha', 'ctype_alnum', 'ctype_space', 'ctype_upper', 'ctype_lower', 'ctype_xdigit', 'ctype_punct', 'ctype_print', 'ctype_graph'])), "\n";
}
