<?php
/**
 * Collation data (runtime/intl/coll.h) for runtime/mod_intl_coll.c, decoded from the host ICU's sort keys.
 *
 * The sort key of one character (NFD-stable) holds its collation elements: the primary weights (level 1), then the
 * secondary and tertiary weights with their runs of common weights compressed. With the tertiary read from a
 * "lower first" collator the case bits come along. collKeyDecode() turns that back into the element list
 * [primary, secondary, tertiary] and collKey() (the same algorithm as the C code) rebuilds the key; every stored
 * character is checked to give the host key back.
 *
 * Stored: the root elements of the characters of COLL_BLOCKS; the code points of other scripts get ICU's implicit
 * weights (Han: in code point order, which is close to ICU's radical-stroke order; the rest after all scripts).
 * Each tailored locale stores its lead byte reordering (ru: Cyrillic first, ...), the characters whose elements
 * differ from the root and its contractions (uz "ch", "oʻ"; es traditional "ll"), found by comparing the keys of
 * letter pairs with the concatenation of their elements. Han tailorings (zh pinyin, ja) are not stored.
 */

declare(strict_types=1);

const COLL_BLOCKS = [[0x0000, 0x1CFF], [0x1D00, 0x1FFF], [0x2000, 0x2BFF], [0x2C00, 0x2E7F], [0x2E80, 0x2FDF],
    [0x3000, 0x33FF], [0xA000, 0xA4FF], [0xA640, 0xA6FF], [0xA700, 0xA7FF], [0xA800, 0xABFF], [0xF900, 0xFAFF],
    [0xFB00, 0xFFFD], [0x1D400, 0x1D7FF], [0x1F000, 0x1FBFF]];
/** tailorings: [name, ICU locale] */
const COLL_TAILORINGS = [['ru', 'ru'], ['uz', 'uz'], ['tr', 'tr'], ['es', 'es'], ['ar', 'ar'], ['ja', 'ja'], ['zh', 'zh'],
    ['de@collation=phonebook', 'de@collation=phonebook'], ['en_US_POSIX', 'en_US_POSIX'], ['es@collation=traditional', 'es@collation=traditional']];

function collIsHan(int $cp): bool
{
    return ($cp >= 0x3400 && $cp <= 0x4DBF) || ($cp >= 0x4E00 && $cp <= 0x9FFF) || ($cp >= 0xF900 && $cp <= 0xFAFF)
        || ($cp >= 0x20000 && $cp <= 0x3FFFF);
}

/** the characters stored: defined, NFD-stable, not Han / Hangul syllables */
function collUniverse(): array
{
    $cps = [];
    foreach (COLL_BLOCKS as [$a, $b]) {
        for ($cp = $a; $cp <= $b; $cp++) {
            if (!IntlChar::isdefined($cp) || collIsHan($cp) || ($cp >= 0xAC00 && $cp <= 0xD7A3) || ($cp >= 0xD800 && $cp <= 0xF8FF)) {
                continue;
            }
            $ch = IntlChar::chr($cp);
            if (Normalizer::normalize($ch, Normalizer::FORM_D) === $ch) {
                $cps[] = $cp;
            }
        }
    }
    return $cps;
}

/** the common-weight runs of a secondary or tertiary level: tokens, with 0 = one common weight */
function collLevelTokens(string $seg, int $low, int $high, int $explicitMin): ?array
{
    $out = [];
    for ($i = 0; $i < strlen($seg); $i++) {
        $b = ord($seg[$i]);
        if ($b >= $explicitMin) {
            $out[] = $b;
        } elseif ($b >= $low && $b <= $low + ($high - $low) / 2) {
            array_push($out, ...array_fill(0, $b - $low + 1, 0));
        } elseif ($b > $low && $b <= $high) {
            array_push($out, ...array_fill(0, $high - $b + 1, 0));
        } else {
            return null;
        }
    }
    return $out;
}

/** 16-bit weights of a level from its tokens: explicit bytes are merged pairwise (from the left) until $n remain */
function collWeights16(array $tok, int $n, int $hiOffset): ?array
{
    while (count($tok) > $n) {
        $merged = false;
        for ($i = 0; $i + 1 < count($tok); $i++) {
            if ($tok[$i] > 0 && $tok[$i] <= 0xFF && $tok[$i + 1] > 0 && $tok[$i + 1] <= 0xFF) {
                array_splice($tok, $i, 2, [($tok[$i] << 8 | $tok[$i + 1]) | 0x10000]);
                $merged = true;
                break;
            }
        }
        if (!$merged) {
            return null;
        }
    }
    if (count($tok) !== $n) {
        return null;
    }
    $out = [];
    foreach ($tok as $t) {
        if ($t === 0) {
            $out[] = 0x0500;
        } elseif ($t > 0xFFFF) {
            $out[] = (($t & 0xFFFF) - ($hiOffset << 8)) & 0xFFFF;
        } else {
            $out[] = (($t - $hiOffset) & 0xFF) << 8;
        }
    }
    return $out;
}

/** primaries of a primary level (backtracking over the primary lengths), a compressed lead byte restored */
function collPrimaries(string $p, int $i, int $lead, array $known, array $compressible, ?array $inv): ?array
{
    if ($i >= strlen($p)) {
        return [];
    }
    $comp = $lead >= 0 && isset($compressible[$lead]);
    if ($comp && ($p[$i] === "\x03" || $p[$i] === "\xFF") && $i + 1 < strlen($p)) {
        $r = collPrimaries($p, $i + 1, -1, $known, $compressible, $inv);
        if ($r !== null) {
            return $r;
        }
    }
    for ($len = $comp ? 3 : 4; $len >= 1; $len--) {
        if ($i + $len > strlen($p)) {
            continue;
        }
        $cand = $comp ? chr($lead) . substr($p, $i, $len) : chr($inv[ord($p[$i])] ?? ord($p[$i])) . substr($p, $i + 1, $len - 1);
        $last = $i + $len === strlen($p);
        // Han-like lead bytes FA..FD: 3-byte primaries
        $han = ord($cand[0]) >= 0xFA && ord($cand[0]) <= 0xFD && strlen($cand) === 3;
        if (!isset($known[$cand]) && !$han && !($last && strlen($cand) >= 2 && $i === 0)) {
            continue;
        }
        $r = collPrimaries($p, $i + $len, ord($cand[0]), $known, $compressible, $inv);
        if ($r !== null) {
            return array_merge([$cand], $r);
        }
    }
    return null;
}

/**
 * elements from the default key and the lower-first key of a string: [[p, s16, t16], ...] with p as an int whose
 * bytes are left aligned (0 = ignorable), s16/t16 the 16-bit secondary / tertiary weights (t16 with its case bits in
 * the high byte; 0x0500 = common)
 */
function collKeyDecode(string $key, string $lkey, array $known, array $compressible, ?array $inv = null): ?array
{
    $parts = explode("\x01", $key);
    $lparts = explode("\x01", $lkey);
    if (count($parts) !== 3 || count($lparts) !== 3) {
        return null;
    }
    $stok = collLevelTokens($parts[1], 0x05, 0x45, 0x46);
    $ttok = collLevelTokens($lparts[2], 0x05, 0x45, 0x46);
    if ($stok === null || $ttok === null) {
        return null;
    }
    $prims = collPrimaries($parts[0], 0, -1, $known, $compressible, $inv);
    if ($prims === null) {
        return null;
    }
    // the number of elements: the larger of the secondary / tertiary counts (pairs of explicit bytes may be one weight)
    $min = min(count($ttok), count($stok));
    foreach ([$min, $min - 1, $min - 2] as $n) {
        $sec = collWeights16($stok, $n, 0);
        $ter = collWeights16($ttok, $n, 0x40);
        if ($sec !== null && $ter !== null) {
            break;
        }
    }
    if ($sec === null || $ter === null || count($prims) > count($ter)) {
        return null;
    }
    $ces = [];
    foreach ($ter as $k => $t) {
        $pb = $prims[$k] ?? '';
        $pv = 0;
        for ($j = 0; $j < strlen($pb); $j++) {
            $pv |= ord($pb[$j]) << (24 - 8 * $j);
        }
        $ces[] = [$pv, $sec[$k], $t];
    }
    return $ces;
}

/** the primary bytes of a weight */
function collPBytes(int $p): string
{
    $s = '';
    for ($sh = 24; $sh >= 0 && ($p & ((1 << ($sh + 8)) - 1)) !== 0; $sh -= 8) {
        $s .= chr(($p >> $sh) & 0xFF);
    }
    return $s;
}

/** the common-weight run encoding shared by the secondary and tertiary levels */
function collCommons(string &$o, int &$count, ?int $next, int $low, int $middle, int $high, int $max, int $common): void
{
    if ($count === 0) {
        return;
    }
    $count--;
    while ($count >= $max) {
        $o .= chr($middle);
        $count -= $max;
    }
    $o .= chr($next !== null && $next > $common ? $high - $count : $low + $count);
    $count = 0;
}

function collW16(int $w): string
{
    return chr($w >> 8) . (($w & 0xFF) ? chr($w & 0xFF) : '');
}

/**
 * the sort key of a list of elements (the algorithm of mod_intl_coll.c) up to the tertiary level: strength 0..2;
 * caseFirst 0 off, 1 lower, 2 upper; reorder: lead byte map or null
 */
function collKey(array $ces, int $strength, int $caseFirst, ?array $reorder, array $compressible, bool $french = false): string
{
    $o = '';
    $prev = 0;
    $prevComp = false;
    foreach ($ces as [$p]) {
        if ($p === 0) {
            continue;
        }
        $b = collPBytes($p);
        $orig = ord($b[0]);
        $l = $reorder !== null ? $reorder[$orig] : $orig;
        if ($l === $prev && $prevComp) {
            $o .= substr($b, 1);
        } else {
            if ($prevComp) {
                $o .= $l < $prev ? "\x03" : "\xFF";
            }
            $o .= chr($l) . substr($b, 1);
        }
        $prev = $l;
        $prevComp = isset($compressible[$orig]);
    }
    if ($strength >= 1) {
        $o .= "\x01";
        $secs = [];
        foreach ($ces as [$p, $s]) {
            if ($s !== 0) {
                $secs[] = $s;
            }
        }
        if ($french) {
            $secs = array_reverse($secs);
        }
        $count = 0;
        foreach ($secs as $s) {
            if ($s === 0x0500) {
                $count++;
                continue;
            }
            collCommons($o, $count, $s, 0x05, 0x25, 0x45, 0x21, 0x0500);
            $o .= collW16($s);
        }
        collCommons($o, $count, null, 0x05, 0x25, 0x45, 0x21, 0x0500);
    }
    if ($strength >= 2) {
        $o .= "\x01";
        [$low, $mid, $high, $max, $common] = match ($caseFirst) {
            0 => [0x05, 0x65, 0xC5, 0x61, 0x0500],
            1 => [0x05, 0x25, 0x45, 0x21, 0x0500],
            default => [0x85, 0xA5, 0xC5, 0x21, 0x8500],
        };
        $count = 0;
        foreach ($ces as [$p, $s, $t]) {
            if ($t === 0) {
                continue;
            }
            $w = match ($caseFirst) {
                0 => $t & 0x3F3F,
                1 => $t,
                default => ($t & 0x3FFF) | [0x8000, 0x4000, 0x0000, 0x0000][$t >> 14],
            };
            if ($w === $common) {
                $count++;
                continue;
            }
            $w = match ($caseFirst) {
                0 => $w + 0xC000,
                1 => $w + 0x4000,
                default => $w,
            };
            collCommons($o, $count, $w, $low, $mid, $high, $max, $common);
            $o .= collW16($w);
        }
        collCommons($o, $count, null, $low, $mid, $high, $max, $common);
    }
    return $o;
}

function collKeyOf(Collator $c, string $s): string
{
    return (string)$c->getSortKey($s);
}

function genCollation(string $out, string $stamp): void
{
    $cps = collUniverse();
    $root = new Collator('root');
    $lower = new Collator('root');
    $lower->setAttribute(Collator::CASE_FIRST, Collator::LOWER_FIRST);
    $keys = [];
    foreach ($cps as $cp) {
        $ch = IntlChar::chr($cp);
        $keys[$cp] = [collKeyOf($root, $ch), collKeyOf($lower, $ch)];
    }
    // known primaries (single-element characters) and the compressible lead bytes
    $known = [];
    $compressible = [];
    foreach ($keys as $cp => [$k]) {
        $parts = explode("\x01", $k);
        if (count($parts) === 3 && $parts[0] !== '' && $parts[1] === "\x05" && $parts[2] === "\x05") {
            $known[$parts[0]] = true;
            $l = ord($parts[0][0]);
            if (!isset($compressible[$l]) && strlen($parts[0]) > 1) {
                $two = explode("\x01", collKeyOf($root, IntlChar::chr($cp) . IntlChar::chr($cp)))[0];
                $compressible[$l] = strlen($two) < 2 * strlen($parts[0]);
            }
        }
    }
    $compressible = array_filter($compressible);
    // primaries also of elements only seen inside expansions: add the 2-byte / 3-byte forms by trying
    $ces = [];
    $bad = [];
    foreach ($keys as $cp => [$k, $lk]) {
        $d = collKeyDecode($k, $lk, $known, $compressible);
        if ($d === null || collKey($d, 2, 0, null, $compressible) !== $k || collKey($d, 2, 1, null, $compressible) !== $lk) {
            $bad[] = $cp;
            continue;
        }
        $ces[$cp] = $d;
    }
    fwrite(STDERR, sprintf("coll: %d characters, %d not decodable (left to the implicit weights)\n", count($ces), count($bad)));
    // the variable top: the highest primary that "shifted" removes
    $shifted = new Collator('root');
    $shifted->setAttribute(Collator::ALTERNATE_HANDLING, Collator::SHIFTED);
    $vt = 0;
    foreach ($ces as $cp => $d) {
        if (count($d) === 1 && $d[0][0] !== 0 && explode("\x01", collKeyOf($shifted, IntlChar::chr($cp)))[0] === '') {
            $vt = max($vt, $d[0][0]);
        }
    }
    // Han: the first primary of U+4E00 and the step
    $han = collKeyDecode(collKeyOf($root, "\u{4E00}"), collKeyOf($lower, "\u{4E00}"), [collPBytes(0) => true] + [explode("\x01", collKeyOf($root, "\u{4E00}"))[0] => true], $compressible);
    $hanBase = $han[0][0];
    // root contractions, tailorings
    $rootContr = collTailoring('root', $ces, $known, $compressible)['contr'];
    $tail = [];
    foreach (COLL_TAILORINGS as [$name, $id]) {
        $tail[$name] = collTailoring($id, $ces, $known, $compressible, $rootContr);
    }
    // Nd digit zeros
    $zeros = [];
    for ($cp = 0; $cp < 0x20000; $cp++) {
        if (IntlChar::charType($cp) === IntlChar::CHAR_CATEGORY_DECIMAL_DIGIT_NUMBER && IntlChar::digit($cp) === 0) {
            $zeros[] = $cp;
        }
    }
    file_put_contents("$out/coll.h", collEmit($stamp, $ces, $compressible, $vt, $hanBase, $tail, $zeros, $rootContr));
}

/** a tailoring: reorder map, changed characters, contractions */
function collTailoring(string $id, array $rootCes, array $known, array $compressible, array $baseContr = []): array
{
    $c = new Collator($id);
    $l = new Collator($id);
    $l->setAttribute(Collator::CASE_FIRST, Collator::LOWER_FIRST);
    // lead byte reordering from the single-element characters
    $map = [];
    foreach ($rootCes as $cp => $d) {
        if (count($d) !== 1 || $d[0][0] === 0) {
            continue;
        }
        $lead = $d[0][0] >> 24;
        if (isset($map[$lead])) {
            continue;
        }
        $rk = explode("\x01", collKey($d, 2, 0, null, $compressible));
        $tk = explode("\x01", collKeyOf($c, IntlChar::chr($cp)));
        if (substr($rk[0], 1) === substr($tk[0], 1) && $rk[1] === $tk[1] && $rk[2] === $tk[2]) {
            $map[$lead] = ord($tk[0][0]);
        }
    }
    $reorder = null;
    foreach ($map as $a => $b) {
        if ($a !== $b) {
            $reorder = [];
            break;
        }
    }
    if ($reorder !== null) {
        // fill the lead bytes not seen: keep the order of the neighbours
        for ($b = 0; $b < 256; $b++) {
            $reorder[$b] = $map[$b] ?? null;
        }
        $last = 0;
        for ($b = 0; $b < 256; $b++) {
            if ($reorder[$b] === null) {
                $reorder[$b] = $b < 3 || $b >= 0xFA ? $b : min(255, $last + 1);
            }
            $last = $reorder[$b];
        }
    }
    $inv = $reorder === null ? null : array_flip($reorder);
    // primaries of the tailoring (in the unreordered space) known to the decoder
    $tknown = $known;
    $chars = [];
    $undo = function (string $key) use ($inv, $compressible): string {
        // the decoder works on unreordered lead bytes: map back the lead of each primary run (approximation:
        // every byte at a run start; tailored keys are short)
        if ($inv === null) {
            return $key;
        }
        $parts = explode("\x01", $key);
        $p = $parts[0];
        if ($p !== '') {
            $p[0] = chr($inv[ord($p[0])] ?? ord($p[0]));
        }
        $parts[0] = $p;
        return implode("\x01", $parts);
    };
    foreach ($rootCes as $cp => $d) {
        $ch = IntlChar::chr($cp);
        $k = collKeyOf($c, $ch);
        if ($k === collKey($d, 2, 0, $reorder, $compressible)) {
            continue;
        }
        $parts = explode("\x01", $undo($k));
        if (count($parts) === 3 && $parts[1] === "\x05" && $parts[2] === "\x05" && $parts[0] !== '') {
            $tknown[$parts[0]] = true;
        }
        $chars[$cp] = [$k, collKeyOf($l, $ch)];
    }
    $out = ['reorder' => $reorder, 'chars' => [], 'contr' => []];
    foreach ($chars as $cp => [$k, $lk]) {
        $d = collKeyDecode($k, $lk, $tknown, $compressible, $inv);
        if ($d !== null && collKey($d, 2, 0, $reorder, $compressible) === $k) {
            $out['chars'][$cp] = $d;
        }
    }
    // contractions among the letters of the scripts in use
    $letters = [];
    foreach (array_merge(range(0x41, 0x5A), range(0x61, 0x7A), range(0x410, 0x44F), [0x451, 0x45E, 0x49B, 0x493, 0x4B3, 0x2BB, 0x2BC, 0x27, 0x2019, 0x60, 0xB7, 0x300, 0x301, 0x303, 0x306, 0x307, 0x308, 0x30A, 0x30C, 0x327, 0x328]) as $cp) {
        $letters[] = $cp;
    }
    $ceOf = fn (int $cp) => $out['chars'][$cp] ?? $rootCes[$cp] ?? null;
    foreach ($letters as $a) {
        foreach ($letters as $b) {
            $ca = $ceOf($a);
            $cb = $ceOf($b);
            if ($ca === null || $cb === null) {
                continue;
            }
            $s = IntlChar::chr($a) . IntlChar::chr($b);
            if (Normalizer::normalize($s, Normalizer::FORM_D) !== $s) {
                continue;
            }
            $k = collKeyOf($c, $s);
            if ($k === collKey($baseContr[$s] ?? array_merge($ca, $cb), 2, 0, $reorder, $compressible)) {
                continue;
            }
            $parts = explode("\x01", $undo($k));
            if (count($parts) === 3 && $parts[1] === "\x05" && $parts[2] === "\x05" && $parts[0] !== '') {
                $tknown[$parts[0]] = true;
            }
            $d = collKeyDecode($k, collKeyOf($l, $s), $tknown, $compressible, $inv);
            if ($d !== null && collKey($d, 2, 0, $reorder, $compressible) === $k) {
                $out['contr'][$s] = $d;
            } else {
                fwrite(STDERR, "coll: $id: contraction " . json_encode($s) . " not decodable\n");
            }
        }
    }
    // precomposed letters whose tailored weights differ from those of their decomposition (zh: á before a)
    foreach ([[0xC0, 0x24F], [0x1E00, 0x1EFF], [0x370, 0x3FF], [0x400, 0x4FF]] as [$lo, $hi]) {
        for ($cp = $lo; $cp <= $hi; $cp++) {
            $ch = IntlChar::chr($cp);
            $nfd = $ch === null ? false : Normalizer::normalize($ch, Normalizer::FORM_D);
            if ($nfd === false || $nfd === $ch || isset($out['contr'][$nfd])) {
                continue;
            }
            $ces = [];
            foreach (preg_split('//u', $nfd, -1, PREG_SPLIT_NO_EMPTY) as $part) {
                $e = $ceOf(IntlChar::ord($part));
                if ($e === null) {
                    continue 2;
                }
                $ces = array_merge($ces, $e);
            }
            $k = collKeyOf($c, $ch);
            if ($k === collKey($out['contr'][$nfd] ?? $baseContr[$nfd] ?? $ces, 2, 0, $reorder, $compressible)) {
                continue;
            }
            $d = collKeyDecode($k, collKeyOf($l, $ch), $tknown, $compressible, $inv);
            if ($d === null || collKey($d, 2, 0, $reorder, $compressible) !== $k) {
                // a letter with a secondary weight below the common one (zh: ā á ǎ à before a): the base letter's
                // element with the key's 16-bit secondary
                $sb = explode("\x01", $k)[1] ?? '';
                if (strlen($sb) === 1 || strlen($sb) === 2) {
                    $d = [$ces[0]];
                    $d[0][1] = strlen($sb) === 1 ? ord($sb) << 8 : (ord($sb[0]) << 8) | ord($sb[1]);
                    // upper case: the tertiary of the precomposed letter can differ from the base letter's
                    for ($x = 0x05; $x <= 0x3F && collKey($d, 2, 0, $reorder, $compressible) !== $k; $x++) {
                        $d[0][2] = ($ces[0][2] & 0xC000) | ($x << 8);
                    }
                }
            }
            if ($d !== null && collKey($d, 2, 0, $reorder, $compressible) === $k) {
                $out['contr'][$nfd] = $d;
            } else {
                fwrite(STDERR, "coll: $id: " . json_encode($ch) . ' (' . bin2hex($k) . ") not decodable\n");
            }
        }
    }
    fwrite(STDERR, sprintf("coll: %s: %s, %d characters, %d contractions\n", $id, $reorder === null ? 'no reordering' : 'reordered', count($out['chars']), count($out['contr'])));
    return $out;
}

/** elements as bytes: per element a header (primary length 0..4, secondary / tertiary not common) and the weights */
function collCeBytes(array $ces): string
{
    $o = chr(count($ces));
    foreach ($ces as [$p, $s, $t]) {
        $pb = collPBytes($p);
        $o .= chr(strlen($pb) | ($s !== 0x0500 ? 8 : 0) | ($t !== 0x0500 ? 16 : 0)) . $pb . ($s !== 0x0500 ? pack('n', $s) : '') . ($t !== 0x0500 ? pack('n', $t) : '');
    }
    return $o;
}

function collCArray(string $name, string $bytes): string
{
    $o = "static const unsigned char {$name}[] = {";
    $vals = array_map('ord', str_split($bytes === '' ? "\0" : $bytes));
    foreach (array_chunk($vals, 40) as $i => $chunk) {
        $o .= ($i ? ",\n    " : "\n    ") . implode(',', $chunk);
    }
    return $o . "};\n";
}

function collEmit(string $stamp, array $ces, array $compressible, int $vt, int $hanBase, array $tail, array $zeros, array $rootContr): string
{
    // root: code point deltas (varint) + elements
    $blob = '';
    $prev = -1;
    foreach ($ces as $cp => $d) {
        $delta = $cp - $prev;
        $prev = $cp;
        while ($delta >= 0x80) {
            $blob .= chr(($delta & 0x7F) | 0x80);
            $delta >>= 7;
        }
        $blob .= chr($delta) . collCeBytes($d);
    }
    $o = "$stamp\n/* collation elements for runtime/mod_intl_coll.c (see tools/gen-intl/coll.php) */\n";
    $o .= '#define COLL_ROOT_N ' . count($ces) . "\n";
    $o .= sprintf("#define COLL_VARIABLE_TOP 0x%08xu\n#define COLL_HAN_BASE 0x%08xu\n", $vt, $hanBase);
    $comp = array_fill(0, 256, 0);
    foreach ($compressible as $l => $_) {
        $comp[$l] = 1;
    }
    $o .= collCArray('coll_compressible', implode('', array_map('chr', $comp)));
    $o .= collCArray('coll_root', $blob);
    $o .= 'static const uint32_t coll_zeros[] = {' . implode(',', $zeros) . "};\n";
    // tailorings: name, reorder table (256 bytes or none), chars, contractions (UTF-8 string + elements)
    $names = [];
    $tail = ['root' => ['reorder' => null, 'chars' => [], 'contr' => $rootContr]] + $tail;
    foreach ($tail as $name => $t) {
        $id = 'coll_t_' . preg_replace('/\W/', '_', $name);
        $b = $t['reorder'] === null ? "\0" : "\1" . implode('', array_map('chr', $t['reorder']));
        $b .= pack('n', count($t['chars']));
        foreach ($t['chars'] as $cp => $d) {
            $b .= pack('N', $cp) . collCeBytes($d);
        }
        $b .= pack('n', count($t['contr']));
        foreach ($t['contr'] as $s => $d) {
            $b .= chr(strlen($s)) . $s . collCeBytes($d);
        }
        $o .= collCArray($id, $b);
        $names[] = "{\"$name\", $id}";
    }
    $o .= "static const struct { const char *name; const unsigned char *data; } coll_tailorings[] = {\n    " . implode(",\n    ", $names) . ",\n    {0, 0}};\n";
    return $o;
}
