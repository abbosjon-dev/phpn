<?php
// intl without ICU (docs/language/intl.md): Normalizer, grapheme_*, IntlChar, idn_*, compared with PHP + ICU 74.2
$strs = ["Café", "e\u{301}", "\u{1E9B}\u{323}", "ﬁ ① ㎒ Ⅻ ½", "한국어", "\u{1100}\u{1161}\u{11A8}", "Ä\u{308}\u{301}", "o\u{302}\u{323}", "Å Ω K", "x\u{315}\u{300}\u{5AE}\u{300}y", "ǅ", "\u{FB2C}", "Ǆǅǆ", "ア゙ｶﾞ", "\u{0958}\u{0915}\u{093C}", "Straße", ""];
foreach ($strs as $s) {
    $o = [];
    foreach ([Normalizer::FORM_D, Normalizer::FORM_KD, Normalizer::FORM_C, Normalizer::FORM_KC, Normalizer::FORM_KC_CF] as $f) {
        $o[] = bin2hex(Normalizer::normalize($s, $f));
        $o[] = var_export(Normalizer::isNormalized($s, $f), true);
    }
    echo implode(' ', $o), "\n";
}
var_dump(Normalizer::normalize("\xff"), normalizer_normalize("abc", Normalizer::NFD));
foreach (["é", "ﬁ", "가", "각", "a", "ab", "Å", "\u{1E9B}"] as $c) {
    echo var_export(Normalizer::getRawDecomposition($c), true), ' ', var_export(Normalizer::getRawDecomposition($c, Normalizer::FORM_KD), true), "\n";
}
$g = ["Hello", "e\u{301}a", "👨‍👩‍👧‍👦 family", "🇺🇿🇺🇸🇯", "क्षत्रिय", "\r\n\r\n", "a\u{200D}b", "👍🏽x", "한국어", "\u{1100}\u{1161}\u{11A8}\u{1100}", "ปีใหม่", "Ǆ", "नमस्ते", "\u{0D15}\u{0D4D}\u{0D37}", "🏳️‍🌈!", "a\u{0308}\u{0301}b"];
foreach ($g as $s) {
    echo grapheme_strlen($s), ' ', grapheme_substr($s, 1, 2), '|', grapheme_substr($s, -2), '|', var_export(grapheme_strpos($s, 'a'), true), "\n";
}
$h = "Ünïcödé straße ÜNÏCÖDÉ e\u{301}x";
var_dump(grapheme_strpos($h, 'ö'), grapheme_stripos($h, 'NÏ'), grapheme_strrpos($h, 'Ü'), grapheme_strripos($h, 'ü'), grapheme_strpos($h, 'e'), grapheme_strpos($h, 'x'),
    grapheme_strstr($h, 'straße'), grapheme_strstr($h, 'straße', true), grapheme_stristr($h, 'STRASSE'), grapheme_stristr($h, 'ünï'), grapheme_strpos($h, 'ö', 5), grapheme_strpos($h, 'É', -3));
var_dump(grapheme_extract("e\u{301}abcdé", 2), grapheme_extract("e\u{301}abcdé", 3, GRAPHEME_EXTR_MAXBYTES), grapheme_extract("e\u{301}abcdé", 3, GRAPHEME_EXTR_MAXCHARS, 0, $next), $next, grapheme_extract("héllo", 2, GRAPHEME_EXTR_COUNT, 2, $next), $next);
var_dump(grapheme_strlen("abc\r\n"), grapheme_substr("abcdef", -10, 3), grapheme_substr("abc", 5), grapheme_strpos("abc", "c", -1));
try {
    grapheme_strpos("äbc", "c", 10);
} catch (ValueError $e) {
    echo $e->getMessage(), "\n";
}
foreach ([0x41, 0x61, 0xE9, 0x130, 0x131, 0x3A3, 0x1C5, 0xDF, 0x660, 0x669, 0x1D7CE, 0x20, 0xA0, 0x2028, 0x9, 0x5F, 0x2D, 0x24, 0x1F600, 0x301, 0x10FFFF, 0xFFFF] as $cp) {
    echo dechex($cp), ': ', IntlChar::charType($cp), ' ', json_encode([IntlChar::isalpha($cp), IntlChar::isdigit($cp), IntlChar::isupper($cp), IntlChar::islower($cp), IntlChar::isspace($cp), IntlChar::isWhitespace($cp), IntlChar::ispunct($cp), IntlChar::isalnum($cp), IntlChar::isdefined($cp), IntlChar::isprint($cp), IntlChar::isgraph($cp), IntlChar::iscntrl($cp), IntlChar::isblank($cp), IntlChar::istitle($cp), IntlChar::isxdigit($cp)]),
        ' ', dechex(IntlChar::toupper($cp)), ' ', dechex(IntlChar::tolower($cp)), ' ', dechex(IntlChar::totitle($cp)), ' ', dechex(IntlChar::foldCase($cp, 0)), ' ', IntlChar::charDigitValue($cp), ' ', var_export(IntlChar::digit($cp), true), ' ', IntlChar::getNumericValue($cp), ' ', IntlChar::getCombiningClass($cp), "\n";
}
var_dump(IntlChar::chr(0x1F600), IntlChar::ord('é'), IntlChar::ord('ab'), IntlChar::chr(0x110000), IntlChar::toupper('ä'), IntlChar::digit('z', 36), IntlChar::forDigit(11, 16), IntlChar::getUnicodeVersion(), IntlChar::UNICODE_VERSION, IntlChar::CHAR_CATEGORY_UPPERCASE_LETTER);
var_dump(IntlChar::getIntPropertyValue(0x1F1E6, IntlChar::PROPERTY_GRAPHEME_CLUSTER_BREAK), IntlChar::getIntPropertyValue('A', IntlChar::PROPERTY_GENERAL_CATEGORY), IntlChar::hasBinaryProperty(0x1F600, 64));
foreach (['bücher.de', 'faß.de', 'ПРИМЕР.рф', 'xn--bcher-kva.de', 'example.com', 'münchen.DE', 'δοκιμή.gr', '日本語.jp', 'a..b', '-abc.com', 'xn--zz.com'] as $d) {
    $a = idn_to_ascii($d, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46, $info);
    $u = idn_to_utf8($d, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46, $info2);
    echo $d, ' => ', var_export($a, true), ' ', $info['errors'], ' ', var_export($info['isTransitionalDifferent'], true), ' | ', var_export($u, true), ' ', $info2['errors'], "\n";
}
echo idn_to_ascii('faß.de', IDNA_NONTRANSITIONAL_TO_ASCII), "\n";

// grapheme clusters of generated strings (a fixed linear congruential sequence)
$pool = [0x61, 0x301, 0x308, 0x200D, 0x1F468, 0x1F469, 0x1F3FD, 0x1F1FA, 0x1F1FF, 0xD, 0xA, 0x1100, 0x1161, 0x11A8, 0xAC00, 0xAC01, 0x915, 0x94D, 0x937, 0x93F, 0x600, 0x903, 0x2764, 0xFE0F, 0x1F44D, 0x20, 0xE33, 0xE01, 0x9CD, 0x995, 0x200C, 0x34F, 0x1F3F3, 0x1F308];
$seed = 7;
$next = function (int $n) use (&$seed): int {
    $seed = ($seed * 1103515245 + 12345) % 2147483648;
    return intdiv($seed, 65536) % $n;
};
for ($k = 0; $k < 300; $k++) {
    $s = '';
    $len = 1 + $next(8);
    for ($i = 0; $i < $len; $i++) {
        $s .= IntlChar::chr($pool[$next(count($pool))]);
    }
    $n = grapheme_strlen($s);
    $parts = [];
    for ($i = 0; $i < $n; $i++) {
        $parts[] = bin2hex(grapheme_substr($s, $i, 1));
    }
    echo $n, ' ', implode('|', $parts), "\n";
}
// normalization, case mapping and properties of the code points up to U+33FF (hashes per 512)
for ($base = 0; $base < 0x3400; $base += 512) {
    $s = '';
    $t = '';
    for ($cp = $base; $cp < $base + 512; $cp++) {
        if ($cp < 0xD800 || $cp > 0xDFFF) {
            $s .= IntlChar::chr($cp) . ' ';
        }
        $t .= IntlChar::charType($cp) . ',' . IntlChar::toupper($cp) . ',' . IntlChar::tolower($cp) . ',' . IntlChar::totitle($cp) . ',' . IntlChar::getCombiningClass($cp) . ';';
    }
    $h = [];
    foreach ([Normalizer::FORM_D, Normalizer::FORM_KD, Normalizer::FORM_C, Normalizer::FORM_KC] as $f) {
        $h[] = substr(md5(Normalizer::normalize($s, $f)), 0, 8);
    }
    echo dechex($base), ' ', implode(' ', $h), ' ', substr(md5($t), 0, 8), "\n";
}
