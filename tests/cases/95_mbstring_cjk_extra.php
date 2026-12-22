<?php
// mbstring: GB18030 (four-byte codes, GB18030-2022's mappings), EUC-TW (CNS 11643 planes 1, 2 and 14) and the
// JIS X 0213 family (EUC-JP-2004, SJIS-2004, ISO-2022-JP-2004 with its combining pairs) — conversion both ways,
// invalid and truncated sequences, substitutes, mb_check_encoding, mb_strcut, mb_str_split, mb_strlen
function show(string $label, string $s): void
{
    echo $label, ': [', bin2hex($s), "]\n";
}

$text = "漢字 abc 中文 \u{20AC}\u{E5E5}\u{9FB4}\u{FE10}\u{1E3F} \u{20B9F}\u{3402} か\u{309A}ㇷ\u{309A}\u{E6}\u{300}\u{2E9}\u{2E5} 丂乂 €";
foreach (['GB18030', 'GB18030-2022', 'EUC-TW', 'EUC-JP-2004', 'SJIS-2004', 'ISO-2022-JP-2004'] as $e) {
    mb_substitute_character(0x3F);
    $x = mb_convert_encoding($text, $e, 'UTF-8');
    show($e, $x);
    echo '  back: ', mb_convert_encoding($x, 'UTF-8', $e), ' check: ', var_export(mb_check_encoding($x, $e), true),
        ' len: ', mb_strlen($x, $e), "\n";
    foreach ([[0, 9], [1, 12], [4, 20], [7, 5]] as [$f, $l]) {
        show("  cut $f,$l", mb_strcut($x, $f, $l, $e));
    }
    echo '  split: ', implode(' ', array_map('bin2hex', array_slice(mb_str_split($x, 3, $e), 0, 6))), "\n";
    mb_substitute_character('long');
    show('  long', mb_convert_encoding("a\u{1F600}b\u{10FFFF}\u{E6}", $e, 'UTF-8'));
    try {
        echo '  ord: ', mb_ord(mb_convert_encoding('丂', $e, 'UTF-8'), $e), ' chr: [', bin2hex(mb_chr(0x4E02, $e)), "]\n";
    } catch (ValueError $x) {
        echo '  ', $x->getMessage(), "\n";
    }
}

// four-byte GB18030 codes: BMP ranges, the supplementary planes, the codes GB18030-2022 decodes otherwise
foreach (["\x81\x30\x81\x30", "\x81\x35\xF4\x37", "\x84\x31\xA4\x39", "\x84\x31\xA5\x30", "\x90\x30\x81\x30",
    "\xE3\x32\x9A\x35", "\xE3\x32\x9A\x36", "\x82\x35\x8F\x33", "\x84\x31\x82\x36", "\xFE\x59", "\xA6\xD9", "\xA8\xBC"] as $s) {
    echo 'GB ', bin2hex($s), ' => ', bin2hex(mb_convert_encoding($s, 'UTF-32BE', 'GB18030')), ' / ',
        bin2hex(mb_convert_encoding($s, 'UTF-32BE', 'GB18030-2022')), "\n";
}

// invalid input
mb_substitute_character(0x25);
$bad = [
    'GB18030' => ["\x80", "\xFF", "\x81", "\x81\x30", "\x81\x30\x81", "\x81\x30\xFF\x30", "\x81\x30\x81\x2F", "\x85\x30\x81\x30", "\x84\x32\x81\x30", "\xE4\x30\x81\x30", "\xA1\x7F", "\xA1\x20"],
    'EUC-TW' => ["\x80", "\x8E\x20", "\x8E\xA1\x20", "\x8E\xA1\xA1\x20", "\x8E\xA2\xA3\x20", "\x8F", "\xA1\x50", "\xFD\xCC", "\x8E\xA3\xA1\xA1", "\xC3\xA1", "\xA1"],
    'EUC-JP-2004' => ["\x8E\xE0", "\x8F\xA2\xA1", "\x8F\xA1\xA1", "\x8F\xA1", "\xA1", "\xA1\x41", "\x80", "\xA4\xF7"],
    'SJIS-2004' => ["\x80", "\xA0\x40", "\xFD\x40", "\x81\x20", "\x81", "\xF0\x40", "\x82\xF5", "\x5C\x7E"],
    'ISO-2022-JP-2004' => ["\x1B\$(Q\x24\x77", "\x1B\$(P\x21\x21", "\x1B\$(P\x22\x21", "\x1B\$(Q\x21", "\x1B(", "\x1B\$(", "\x1BZ", "\x1B\$B\x30\x21\x1B(B", "\x80", "\x1B\$(X"],
];
foreach ($bad as $e => $list) {
    foreach ($list as $s) {
        $before = mb_get_info('illegal_chars');
        echo $e, ' ', bin2hex($s), ' => ', bin2hex(mb_convert_encoding($s, 'UTF-16BE', $e)), ' errors ',
            mb_get_info('illegal_chars') - $before, ' check ', var_export(mb_check_encoding($s, $e), true), "\n";
    }
}

// combining pairs: a pair, its first half alone, and a first half followed by something else
foreach (['EUC-JP-2004', 'SJIS-2004', 'ISO-2022-JP-2004'] as $e) {
    foreach (["\u{304B}\u{309A}", "\u{304B}", "\u{304B}A", "\u{254}\u{301}", "\u{254}\u{300}", "\u{2E9}\u{2E5}", "\u{2E5}\u{2E9}", "\u{31F7}\u{309A}x"] as $u) {
        echo $e, ' ', bin2hex($u), ' => ', bin2hex(mb_convert_encoding($u, $e, 'UTF-8')), "\n";
    }
}

// what the CJK encodings make of a text in mb_detect_encoding
echo mb_detect_encoding(mb_convert_encoding('中文字符', 'GB18030', 'UTF-8'), ['UTF-8', 'GB18030', 'EUC-TW'], true), ' ',
    mb_detect_encoding(mb_convert_encoding('漢字かな', 'SJIS-2004', 'UTF-8'), ['UTF-8', 'EUC-JP-2004', 'SJIS-2004'], true), "\n";
var_dump(mb_encoding_aliases('EUC-TW'), mb_preferred_mime_name('SJIS-2004'));
