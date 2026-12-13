<?php
// mbstring: the stateful encodings (ISO-2022-JP family, ISO-2022-KR, HZ, UTF-7, UTF7-IMAP), the mobile emoji
// encodings and SJIS-mac — conversion, invalid sequences, substitutes, mb_check_encoding, mb_strcut —
// and mb_encode_mimeheader's folding
function show(string $label, string $s): void
{
    echo $label, ': ', bin2hex($s), "\n";
}

$text = "漢字 abc カナ ｶﾞ";
foreach (['ISO-2022-JP', 'JIS', 'ISO-2022-JP-MS', 'CP50220', 'CP50221', 'CP50222', 'ISO-2022-JP-KDDI', 'ISO-2022-KR', 'HZ', 'UTF-7', 'UTF7-IMAP'] as $e) {
    mb_substitute_character(0x3F);
    $x = mb_convert_encoding($text . "한~+&", $e, 'UTF-8');
    show($e, $x);
    echo '  back: ', mb_convert_encoding($x, 'UTF-8', $e), ' check: ', var_export(mb_check_encoding($x, $e), true), "\n";
    foreach ([[0, 9], [1, 12], [4, 20], [7, 5]] as [$f, $l]) {
        show("  cut $f,$l", mb_strcut($x, $f, $l, $e));
    }
    mb_substitute_character('long');
    show('  long', mb_convert_encoding("a\u{1F600}b\u{10FFFF}", $e, 'UTF-8'));
}

// invalid input: escapes, truncated sequences, base64 runs
mb_substitute_character(0x25);
$bad = [
    'ISO-2022-JP' => ["\x1B\$B\x30", "\x1B(Z", "\x0E!", "\x1B\$B!!\x1B", "\xDAK"],
    'JIS' => ["\x1B(I\x31\x1B(B", "\x0E\x31\x0F", "\x1B\$(D\x22\x2F"],
    'ISO-2022-KR' => ["\x1B\$)C\x0E\x22\x66\x0F", "\x1BA)BC", "\x1B\$A", "\x0E!"],
    'HZ' => ["~{!,~}", "~x", "~{\x21", "~", "~~"],
    'UTF-7' => ["+AGE", "+AGEx", "+2D3-", "+?x", "A + B", "~\\"],
    'UTF7-IMAP' => ["&AGE-", "&ACY-", "&AGEB", "&2AE", "&?x", "&-"],
];
foreach ($bad as $e => $list) {
    foreach ($list as $s) {
        $before = mb_get_info('illegal_chars');
        echo $e, ' ', bin2hex($s), ' => ', bin2hex(mb_convert_encoding($s, 'UTF-16BE', $e)), ' errors ',
            mb_get_info('illegal_chars') - $before, ' check ', var_export(mb_check_encoding($s, $e), true), "\n";
    }
}

// mobile emoji and SJIS-mac sequences
foreach (['SJIS-Mobile#DOCOMO', 'SJIS-Mobile#KDDI', 'SJIS-Mobile#SOFTBANK', 'UTF-8-Mobile#KDDI'] as $e) {
    show($e, mb_convert_encoding("\u{2600}#\u{20E3}\u{1F1EF}\u{1F1F5}", $e, 'UTF-8'));
}
show('SJIS-mac', mb_convert_encoding("\u{2474}\u{2160}", 'SJIS-mac', 'UTF-8'));
echo mb_detect_encoding('A +ZeVnLIqe- B', 'UTF-8, UTF-7', true), ' ', var_export(mb_detect_encoding('A + B', 'UTF-7', true), true), "\n";

// mb_encode_mimeheader: plain words kept and folded, the rest encoded in words of at most 75 columns
foreach (['Q', 'B'] as $m) {
    foreach ([0, 30] as $indent) {
        echo mb_encode_mimeheader('Subject: word1 word2 word3 word4 word5 word6 word7 word8 word9 word10 ' . str_repeat('日本語', 6), 'UTF-8', $m, "\n", $indent), "\n";
    }
    echo mb_encode_mimeheader("x ab  ab \u{e9} ", 'ISO-2022-JP', $m, '|'), "\n";
}
var_dump(mb_encode_mimeheader('a '), mb_encode_mimeheader('?', 'ASCII', 'Q'), mb_encode_mimeheader('S4', 'ASCII', 'B', "\n", 73));
