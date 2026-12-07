<?php
declare(strict_types=1);

/**
 * runtime/intl/unicode.h: the Unicode character data of runtime/mod_intl_uni.c, read from the host ICU:
 *
 *   uni_dec_key / uni_dec_off / uni_dec_pool   decompositions (raw, one level), sorted by code point: key = cp |
 *                                              compat << 21 | composition-excluded << 22 | UTF-8 length << 23
 *   uni_ccc                                    canonical combining classes: (start | ccc << 21, end) pairs
 *   uni_prop                                   ranges: start | value << 21; value = general category (5 bits) |
 *                                              grapheme cluster break << 5 (5 bits) | Extended_Pictographic << 10
 *                                              (the value holds up to the next start)
 *   uni_incb                                   Indic conjunct break (GB9c): consonants and linkers, (start | kind << 21)
 *   uni_case                                   simple case mappings: ranges (start | kind << 21 | stride2 << 23,
 *                                              count, delta); kind 0 lower, 1 upper, 2 title
 *   uni_special                                full case mappings that differ from the simple ones (UTF-8)
 */
function genUnicode(string $out, string $stamp): void
{
    $decKeys = [];
    $decPool = '';
    $decOff = [];
    $ccc = [];
    $props = [];
    $case = [[], [], []];
    $special = [];
    $prevProp = -1;
    $cccStart = -1;
    $cccVal = 0;
    for ($cp = 0; $cp <= 0x10FFFF; $cp++) {
        $sur = $cp >= 0xD800 && $cp <= 0xDFFF;
        $c = $sur ? '' : IntlChar::chr($cp);
        // decompositions (Hangul syllables are algorithmic)
        if (!$sur && ($cp < 0xAC00 || $cp > 0xD7A3)) {
            $canon = Normalizer::getRawDecomposition($c, Normalizer::FORM_D);
            $compat = Normalizer::getRawDecomposition($c, Normalizer::FORM_KD);
            $d = null;
            $isCompat = 0;
            if ($canon !== null && $canon !== '') {
                $d = $canon;
            } elseif ($compat !== null && $compat !== '') {
                $d = $compat;
                $isCompat = 1;
            }
            if ($d !== null) {
                $excl = $isCompat ? 0 : (Normalizer::normalize($c, Normalizer::FORM_C) !== $c ? 1 : 0);
                $decKeys[] = $cp | $isCompat << 21 | $excl << 22 | strlen($d) << 23;
                $decOff[] = strlen($decPool);
                $decPool .= $d;
            }
        }
        // combining classes
        $cc = IntlChar::getCombiningClass($cp);
        if ($cc !== $cccVal || $cc === 0) {
            if ($cccVal !== 0) {
                $ccc[] = [$cccStart | $cccVal << 21, $cp - 1];
            }
            $cccStart = $cp;
            $cccVal = $cc;
        }
        // general category, grapheme break, Extended_Pictographic
        $v = IntlChar::charType($cp) | IntlChar::getIntPropertyValue($cp, IntlChar::PROPERTY_GRAPHEME_CLUSTER_BREAK) << 5
            | (IntlChar::hasBinaryProperty($cp, 64) ? 1 : 0) << 10;
        if ($v !== $prevProp) {
            $props[] = $cp | $v << 21;
            $prevProp = $v;
        }
        // simple case mappings
        foreach ([IntlChar::tolower($cp), IntlChar::toupper($cp), IntlChar::totitle($cp)] as $k => $m) {
            if ($m !== $cp) {
                $case[$k][$cp] = $m - $cp;
            }
        }
        // full case mappings that differ from the simple ones
        if (!$sur && IntlChar::isdefined($cp)) {
            $up = mb_strtoupper($c, 'UTF-8');
            $lo = mb_strtolower($c, 'UTF-8');
            $fold = mb_convert_case($c, MB_CASE_FOLD, 'UTF-8');
            if (mb_strlen($up, 'UTF-8') > 1 || mb_strlen($lo, 'UTF-8') > 1 || mb_strlen($fold, 'UTF-8') > 1) {
                $special[$cp] = [$lo, $up, mb_convert_case($c, MB_CASE_TITLE, 'UTF-8'), $fold];
            }
        }
    }
    // Indic conjunct break classes, found the way ICU segments them
    $incb = [];
    $ka = "\u{915}";
    $virama = "\u{94D}";
    foreach ([[0x0900, 0x097F], [0x0980, 0x09FF], [0x0A80, 0x0AFF], [0x0B00, 0x0B7F], [0x0C00, 0x0C7F], [0x0D00, 0x0D7F]] as [$a, $b]) {
        for ($cp = $a; $cp <= $b; $cp++) {
            $c = IntlChar::chr($cp);
            if (!IntlChar::isdefined($cp)) {
                continue;
            }
            if (IntlChar::getCombiningClass($cp) === 9 && grapheme_strlen(IntlChar::chr($a + 0x15) . $c . IntlChar::chr($a + 0x15)) === 1) {
                $incb[] = $cp | 2 << 21; // linker
            } elseif (IntlChar::charType($cp) === IntlChar::CHAR_CATEGORY_OTHER_LETTER && grapheme_strlen($ka . $virama . $c) === 1) {
                $incb[] = $cp | 1 << 21; // consonant
            }
        }
    }
    // case ranges: runs with the same delta and a stride of 1 or 2
    $caseRows = [];
    foreach ($case as $kind => $map) {
        ksort($map);
        $cps = array_keys($map);
        $n = count($cps);
        for ($i = 0; $i < $n;) {
            $start = $cps[$i];
            $delta = $map[$start];
            $stride = 0;
            $count = 1;
            if ($i + 1 < $n && $map[$cps[$i + 1]] === $delta && ($cps[$i + 1] - $start === 1 || $cps[$i + 1] - $start === 2)) {
                $stride = $cps[$i + 1] - $start;
                while ($i + $count < $n && $cps[$i + $count] === $start + $count * $stride && $map[$cps[$i + $count]] === $delta) {
                    $count++;
                }
            }
            $caseRows[] = [$start | $kind << 21 | ($stride === 2 ? 1 : 0) << 23, $count, $delta];
            $i += $count;
        }
    }
    // sorted by kind, then start (the runtime finds each kind's slice)
    usort($caseRows, fn ($a, $b) => (($a[0] >> 21) & 3) <=> (($b[0] >> 21) & 3) ?: ($a[0] & 0x1FFFFF) <=> ($b[0] & 0x1FFFFF));
    $specRows = [];
    $specPool = '';
    foreach ($special as $cp => $forms) {
        $offs = [];
        foreach ($forms as $f) {
            $offs[] = strlen($specPool) | strlen($f) << 16;
            $specPool .= $f;
        }
        $specRows[] = array_merge([$cp], $offs);
    }

    $h = "$stamp\n/* Unicode " . implode('.', array_slice(IntlChar::getUnicodeVersion(), 0, 2)) . " character data for runtime/mod_intl_uni.c (see tools/gen-intl/unicode.php) */\n";
    $h .= '#define UNI_DEC_N ' . count($decKeys) . "\n";
    $h .= 'static const uint32_t uni_dec_key[] = {' . cInts($decKeys) . "};\n";
    $h .= 'static const uint16_t uni_dec_off[] = {' . cInts($decOff) . "};\n";
    $h .= 'static const char uni_dec_pool[] = ' . cString($decPool) . ";\n";
    $h .= '#define UNI_CCC_N ' . count($ccc) . "\n";
    $h .= 'static const uint32_t uni_ccc[] = {' . cInts(array_merge(...$ccc)) . "};\n";
    $h .= '#define UNI_PROP_N ' . count($props) . "\n";
    $h .= 'static const uint32_t uni_prop[] = {' . cInts($props) . "};\n";
    $h .= '#define UNI_INCB_N ' . count($incb) . "\n";
    $h .= 'static const uint32_t uni_incb[] = {' . cInts($incb) . "};\n";
    $h .= '#define UNI_CASE_N ' . count($caseRows) . "\n";
    $h .= 'static const uint32_t uni_case_key[] = {' . cInts(array_column($caseRows, 0)) . "};\n";
    $h .= 'static const uint16_t uni_case_count[] = {' . cInts(array_column($caseRows, 1)) . "};\n";
    $h .= 'static const int32_t uni_case_delta[] = {' . cInts(array_column($caseRows, 2)) . "};\n";
    $h .= '#define UNI_SPECIAL_N ' . count($specRows) . "\n";
    $h .= 'static const uint32_t uni_special[] = {' . cInts(array_merge(...$specRows)) . "};\n";
    $h .= 'static const char uni_special_pool[] = ' . cString($specPool) . ";\n";
    file_put_contents("$out/unicode.h", $h);
    printf("unicode: %d decompositions (%d bytes), %d ccc ranges, %d property ranges, %d case ranges, %d special\n",
        count($decKeys), strlen($decPool), count($ccc), count($props), count($caseRows), count($specRows));
}
