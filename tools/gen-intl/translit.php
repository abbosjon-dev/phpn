<?php
/**
 * Transliteration tables (runtime/intl/translit.h) for lib/intl_translit.php, learned from the host ICU.
 *
 * ICU's transliterators are rule sets with contexts; PHP cannot read the rules, so each script transliterator is
 * stored as what it does: the output of every source character at the start of a word ("^c") and inside a word
 * ("c": after a neutral letter of the script), plus the character pairs whose output is not the concatenation of
 * the single outputs (uz "ША" -> "SHA", uz "ае" -> "aye", kana "っか" -> "kka"). lib/intl_translit.php applies the
 * longest match left to right. Contexts wider than two characters are not learned (docs/language/intl.md).
 * Han-Latin: the reading of each URO character (the syllables are separated by spaces); Hangul goes through Jamo.
 */

declare(strict_types=1);

/** [id, source ranges, neutral letter, pairs: learn pairs] */
const TR_TABLES = [
    ['Latin-ASCII', [[0x3000, 0x303F], [0x00A0, 0x024F], [0x0250, 0x02FF], [0x1E00, 0x1EFF], [0x2000, 0x215F], [0x2190, 0x21FF], [0x2C60, 0x2C7F], [0xA720, 0xA7FF], [0xFB00, 0xFB06], [0xFF01, 0xFF5E], [0x2460, 0x24FF], [0x3000, 0x3000]], 'x', false],
    ['Cyrillic-Latin', [[0x0400, 0x04FF], [0x0500, 0x052F]], 'б', true],
    // Latin-Cyrillic works on NFD like Greek-Latin
    ['Latin-Cyrillic', [[0x41, 0x5A], [0x61, 0x7A], [0xC0, 0x24F], [0x300, 0x308], [0x30A, 0x30C], [0x327, 0x328], [0x2B9, 0x2BC], [0x27, 0x27], [0x2019, 0x2019]], 'b', true],
    ['uz_Cyrl-uz_Latn', [[0x0400, 0x04FF], [0x2BC, 0x2BC]], 'б', true],
    ['uz_Latn-uz_Cyrl', [[0x41, 0x5A], [0x61, 0x7A], [0x300, 0x308], [0x30C, 0x30C], [0x327, 0x327], [0x2BB, 0x2BC], [0x27, 0x27], [0x2018, 0x2019], [0x60, 0x60]], 'b', true],
    // Greek-Latin works on NFD (lib/intl_translit.php decomposes Greek first and composes the result)
    ['Greek-Latin', [[0x0370, 0x03FF], [0x0300, 0x0345]], 'β', true],
    ['Arabic-Latin', [[0x0600, 0x06FF]], 'ب', true],
    ['Hebrew-Latin', [[0x0590, 0x05FF]], 'ב', true],
    ['Armenian-Latin', [[0x0530, 0x058F]], 'բ', true],
    ['Georgian-Latin', [[0x10A0, 0x10FF]], 'ბ', true],
    ['Hiragana-Latin', [[0x3041, 0x309F], [0x30FC, 0x30FC]], 'か', true],
    ['Katakana-Latin', [[0x30A0, 0x30FF], [0x31F0, 0x31FF], [0xFF66, 0xFF9F]], 'カ', true],
    ['Jamo-Latin', [[0x1100, 0x11FF]], null, true],
    ['Thai-Latin', [[0x0E00, 0x0E7F]], 'ก', true],
    ['Devanagari-Latin', [[0x0900, 0x097F]], 'क', true],
];

/** the transliterators that decompose (NFD) their input first and compose (NFC) the result */
const TR_NFD = ['Greek-Latin', 'Latin-Cyrillic', 'uz_Latn-uz_Cyrl'];

function trChars(array $ranges): array
{
    $out = [];
    foreach ($ranges as [$a, $b]) {
        for ($cp = $a; $cp <= $b; $cp++) {
            if (IntlChar::isdefined($cp)) {
                $out[] = IntlChar::chr($cp);
            }
        }
    }
    return $out;
}

/** the output of $s after the neutral letter $k (null: not separable) */
function trMid(Transliterator $t, ?string $k, string $s): ?string
{
    if ($k === null) {
        return $t->transliterate($s);
    }
    $pre = $t->transliterate($k);
    $all = $t->transliterate($k . $s);
    return str_starts_with($all, $pre) ? substr($all, strlen($pre)) : null;
}

/** a table: key => output; "^key" = at the start of a word */
function trLearn(string $id, array $ranges, ?string $k, bool $pairs): array
{
    $t = Transliterator::create($id);
    $chars = trChars($ranges);
    if (in_array($id, TR_NFD, true)) {
        $chars = array_values(array_filter($chars, fn ($c) => Normalizer::normalize($c, Normalizer::FORM_D) === $c));
    }
    $start = [];
    $mid = [];
    $tab = [];
    foreach ($chars as $c) {
        $start[$c] = $t->transliterate($c);
        $mid[$c] = trMid($t, $k, $c) ?? $start[$c];
        if ($mid[$c] !== $c) {
            $tab[$c] = $mid[$c];
        }
        if ($start[$c] !== $mid[$c]) {
            $tab['^' . $c] = $start[$c];
        }
    }
    if ($pairs) {
        // the letters (and marks) of the source script only
        $letters = array_values(array_filter($chars, function ($c) use ($start) {
            $gc = IntlChar::charType(IntlChar::ord($c));
            return in_array($gc, [IntlChar::CHAR_CATEGORY_UPPERCASE_LETTER, IntlChar::CHAR_CATEGORY_LOWERCASE_LETTER,
                IntlChar::CHAR_CATEGORY_OTHER_LETTER, IntlChar::CHAR_CATEGORY_MODIFIER_LETTER, IntlChar::CHAR_CATEGORY_NON_SPACING_MARK,
                IntlChar::CHAR_CATEGORY_COMBINING_SPACING_MARK, IntlChar::CHAR_CATEGORY_TITLECASE_LETTER], true) || in_array($c, ["'", '’', '`'], true);
        }));
        foreach ($letters as $a) {
            foreach ($letters as $b) {
                $s = $a . $b;
                $ts = $t->transliterate($s);
                if ($ts !== $start[$a] . $mid[$b]) {
                    $tab['^' . $s] = $ts;
                }
                $tm = trMid($t, $k, $s);
                if ($tm !== null && $tm !== $mid[$a] . $mid[$b]) {
                    $tab[$s] = $tm;
                }
            }
        }
    }
    return $tab;
}

/** the share of $n random strings of the table's letters that the table transliterates like ICU (a check) */
function trCheck(string $id, array $tab, array $ranges, int $n): float
{
    $t = Transliterator::create($id);
    $chars = array_values(array_filter(trChars($ranges), fn ($c) => IntlChar::isalpha(IntlChar::ord($c))));
    if (!$chars) {
        return 1.0;
    }
    mt_srand(11);
    $ok = 0;
    for ($i = 0; $i < $n; $i++) {
        $s = '';
        $len = mt_rand(2, 7);
        for ($j = 0; $j < $len; $j++) {
            $s .= $chars[mt_rand(0, count($chars) - 1)];
        }
        $got = in_array($id, TR_NFD, true) ? Normalizer::normalize(trApply($tab, Normalizer::normalize($s, Normalizer::FORM_D)), Normalizer::FORM_C) : trApply($tab, $s);
        if ($got === $t->transliterate($s)) {
            $ok++;
        }
    }
    return $ok / $n;
}

/** the algorithm of lib/intl_translit.php (__IntlTr::table) */
function trApply(array $tab, string $s): string
{
    $cps = preg_split('//u', $s, -1, PREG_SPLIT_NO_EMPTY);
    $o = '';
    $n = count($cps);
    for ($i = 0; $i < $n;) {
        $word = $i === 0 || !IntlChar::isalpha(IntlChar::ord($cps[$i - 1])) && IntlChar::charType(IntlChar::ord($cps[$i - 1])) !== IntlChar::CHAR_CATEGORY_NON_SPACING_MARK;
        $done = false;
        foreach ([2, 1] as $len) {
            if ($i + $len > $n) {
                continue;
            }
            $key = implode('', array_slice($cps, $i, $len));
            if ($word && isset($tab['^' . $key])) {
                $o .= $tab['^' . $key];
            } elseif (isset($tab[$key])) {
                $o .= $tab[$key];
            } elseif ($len === 1) {
                $o .= $key;
            } else {
                continue;
            }
            $i += $len;
            $done = true;
            break;
        }
    }
    return $o;
}

function genTranslit(string $out, string $stamp): void
{
    $blobs = [];
    foreach (TR_TABLES as [$id, $ranges, $k, $pairs]) {
        $tab = $id === 'Jamo-Latin' ? trJamo() : trLearn($id, $ranges, $k, $pairs);
        $check = $id === 'Jamo-Latin' ? 1.0 : trCheck($id, $tab, $ranges, 2000);
        fwrite(STDERR, sprintf("translit: %s: %d entries, %.1f%% of random strings like ICU\n", $id, count($tab), $check * 100));
        $blobs[$id] = $tab;
    }
    // CJK punctuation in Han runs (Han-Latin: "。" -> ".")
    $blobs['Han-Punct'] = array_filter(trLearn('Han-Latin', [[0x3000, 0x303F], [0xFF01, 0xFF5E]], null, false), fn ($k) => $k[0] !== '^', ARRAY_FILTER_USE_KEY);
    // Han-Latin: the reading of each character, as an index into the list of readings
    $t = Transliterator::create('Han-Latin');
    $syl = ['' => 0];
    $idx = [];
    for ($cp = 0x4E00; $cp <= 0x9FFF; $cp++) {
        $r = $t->transliterate(IntlChar::chr($cp));
        $r = $r === IntlChar::chr($cp) ? '' : $r;
        $idx[] = $syl[$r] ??= count($syl);
    }
    $o = "$stamp\n/* transliteration tables for lib/intl_translit.php (see tools/gen-intl/translit.php): key \\x1f output \\x1e */\n";
    $names = [];
    foreach ($blobs as $id => $tab) {
        $s = '';
        foreach ($tab as $key => $v) {
            $s .= $key . "\x1F" . $v . "\x1E";
        }
        $var = 'tr_' . preg_replace('/\W/', '_', $id);
        $o .= trCString($var, $s);
        $names[] = "{\"$id\", $var, sizeof($var) - 1}";
    }
    $o .= trCString('tr_han_syl', implode("\n", array_keys($syl)) . "\n");
    $o .= 'static const uint16_t tr_han_idx[] = {' . implode(',', $idx) . "};\n";
    $o .= "static const struct { const char *id; const char *data; size_t len; } tr_tables[] = {\n    " . implode(",\n    ", $names) . ",\n    {0, 0, 0}};\n";
    file_put_contents("$out/translit.h", $o);
}

/**
 * Jamo-Latin: syllables are decomposed to Jamo; the boundaries between a syllable's last Jamo (vowel or final) and
 * the next initial are learned in syllable context ("강아" -> "gang-a")
 */
function trJamo(): array
{
    $t = Transliterator::create('Hangul-Latin');
    $tab = [];
    $l = trChars([[0x1100, 0x1112]]);
    $v = trChars([[0x1161, 0x1175]]);
    $f = trChars([[0x11A8, 0x11C2]]);
    foreach (array_merge($l, $v, $f) as $c) {
        $tab[$c] = $t->transliterate($c);
    }
    $nfc = fn ($s) => Normalizer::normalize($s, Normalizer::FORM_C);
    // [prefix that completes a syllable before a, a] for vowels and finals
    $ends = [];
    foreach ($v as $c) {
        $ends[] = ["\u{1100}", $c];
    }
    foreach ($f as $c) {
        $ends[] = ["\u{1100}\u{1161}", $c];
    }
    foreach ($ends as [$pre, $a]) {
        foreach ($l as $b) {
            $full = $t->transliterate($nfc($pre . $a . $b . "\u{1161}"));
            $head = $t->transliterate($nfc($pre));
            $want = $head . $tab[$a] . $tab[$b] . 'a';
            if ($full !== $want && str_starts_with($full, $head) && str_ends_with($full, 'a')) {
                $tab[$a . $b] = substr($full, strlen($head), -1);
            }
        }
    }
    return $tab;
}

function trCString(string $name, string $s): string
{
    $o = "static const char {$name}[] =";
    foreach (str_split($s, 100) as $chunk) {
        $o .= "\n    \"" . strtr(addcslashes($chunk, "\"\\\x00..\x1F?"), []) . '"';
    }
    if ($s === '') {
        $o .= ' ""';
    }
    return $o . ";\n";
}
