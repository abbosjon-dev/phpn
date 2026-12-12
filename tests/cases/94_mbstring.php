<?php
// mbstring: table-driven conversions, errors and substitution, PHP's byte-level search / cut / split,
// final sigma, mb_ereg*, MIME headers, kana, mb_convert_variables
$sj = mb_convert_encoding("日本語テキスト", 'SJIS', 'UTF-8');
echo bin2hex($sj), "\n", mb_convert_encoding($sj, 'UTF-8', 'SJIS'), "\n";
foreach (['EUC-JP', 'CP932', 'BIG-5', 'EUC-KR', 'UHC', 'CP936', 'ISO-2022-JP', 'UTF-7', 'UTF-16LE', 'Windows-1251', 'KOI8-R'] as $e) {
    $x = @mb_convert_encoding("Aé日Ж한", $e, 'UTF-8');
    echo $e, ': ', bin2hex($x), ' ', mb_convert_encoding($x, 'UTF-8', $e), "\n";
}
var_dump(mb_convert_encoding("\x81\x3a", 'UTF-8', 'CP950'), bin2hex(mb_convert_encoding("\x8f\xff\xff\xed\xc8", 'UTF-16BE', 'EUC-JP')));
mb_substitute_character(0x25);
var_dump(mb_convert_encoding("a\xFFb", 'ASCII', 'UTF-8'), mb_get_info('illegal_chars') > 0);
mb_substitute_character('long');
var_dump(mb_convert_encoding("a日b", 'ASCII', 'UTF-8'));
mb_substitute_character('entity');
var_dump(mb_convert_encoding("a日b", 'ISO-8859-1', 'UTF-8'));
mb_substitute_character(0x3F);
var_dump(mb_check_encoding("\xE3\x81", 'UTF-8'), mb_check_encoding("abc", 'UTF-8'), mb_scrub("a\xE3\x81b"));
var_dump(mb_detect_encoding("foobar.", "7bit"), mb_detect_encoding("foobar.", "7bit,ascii"), mb_detect_encoding("héllo", "ASCII,UTF-8,ISO-8859-1"));
$s = "ab\x80c\xE3\x81d";
var_dump(mb_strpos($s, "c"), mb_strlen($s), mb_str_split($s, 2), bin2hex(mb_strcut($s, 1, 4)), mb_substr("añbç", 1, 2));
var_dump(mb_strpos("a\0\0\xD8b\0", "c", 0, 'UTF-16LE'), bin2hex(mb_strcut("a\0\0\xD8b\0", 1, 4, 'UTF-16LE')), mb_str_split("\x80\xA1abc", 2, 'SJIS'));
var_dump(mb_stripos("ÄÖÜ straße", "STRASSE"), mb_stripos("ÄÖÜ STRAẞE", "straße"), mb_strrpos("abcabc", "b", -3), mb_strstr("user@example.com", "@", true), mb_strrichr("aXbxc", "x"));
var_dump(mb_substr_count("ababab", "ab"), mb_str_pad("日本", 6, "・", STR_PAD_BOTH), mb_strwidth("日本abc"), mb_strimwidth("日本語テキスト", 0, 8, "…"));
var_dump(mb_strtolower("ΣΑΣ ΑΣ."), mb_strtolower("A" . str_repeat(".", 70) . "Σ"), mb_convert_case("hello wORLD ǆ", MB_CASE_TITLE), mb_strtoupper("straße"), mb_ucfirst("élan"), mb_trim("\u{3000} x \u{3000}"));
var_dump(mb_ereg("(\d+)-(\w+)", "ab 12-cd", $m), $m, mb_ereg_replace("[aeiou]", "[\\0]", "héllo world"), mb_split("\s*,\s*", "a , b,c"));
mb_ereg_search_init("abc 123 def 45");
for ($k = 0; $k < 3; $k++) {
    $r = mb_ereg_search_regs("\d+");
    var_dump($r ? $r[0] : $r, mb_ereg_search_getpos());
}
var_dump(mb_ereg_replace_callback("\d", fn($m) => $m[0] * 2, "a1b2"), mb_regex_set_options(), mb_ereg_match("a", "abc"));
var_dump(mb_decode_mimeheader("=?UTF-8?B?w6nDqQ==?= x =?ISO-8859-1?Q?caf=E9?="), mb_encode_mimeheader("Subject: héllo"));
var_dump(mb_convert_kana("ｱｲｳｶﾞ abc", "KVA"), mb_convert_kana("アイウガ", "k"));
$v = ['x' => mb_convert_encoding("é", 'ISO-8859-1', 'UTF-8')];
var_dump(mb_convert_variables('UTF-8', 'ISO-8859-1', $v), $v);
try {
    mb_str_pad("a", 5, "");
} catch (ValueError $e) {
    echo $e->getMessage(), "\n";
}
try {
    mb_convert_encoding("a", "nope");
} catch (ValueError $e) {
    echo $e->getMessage(), "\n";
}
$a = [];
for ($i = 0; $i < 30000; $i++) {
    $a["k$i"] = $i;
}
$n = 0;
while ($a) {
    $n += array_pop($a);
}
var_dump($n);
