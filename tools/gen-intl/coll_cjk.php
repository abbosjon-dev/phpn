<?php
/**
 * Han collation data for runtime/mod_intl_coll.c.
 *
 * Root: ICU gives every Han character a 3-byte primary (lead bytes FA..FD) in radical-stroke order; the primaries
 * are consecutive steps of 2 from the first one, so a character's weight is its rank in that order. coll.h stores
 * the Han code point runs and the ranks of their characters as a nibble-coded delta stream (collHanEmit).
 *
 * Tailorings (only linked when the locale is: runtime/intl/coll_cjk.json, Driver::intlExtraTables):
 *  - zh (pinyin) and ja give the characters they order a 1- or 2-byte primary of their own, already in the
 *    reordered space, with common secondary / tertiary weights: coll_cjk_zh.h / coll_cjk_ja.h list the characters
 *    in primary order with the primary deltas;
 *  - ko sorts a Hanja with the Hangul syllable of its reading: the elements of the syllable's jamo with the
 *    secondary (and maybe the tertiary) weight of the last one replaced: coll_cjk_ko.h lists the Hanja with their
 *    syllable and weights.
 * The other Han characters keep the root weight with the tailoring's reordered lead byte.
 */

declare(strict_types=1);

/** the Han ranges with root radical-stroke weights */
const COLL_HAN_SCAN = [[0x3400, 0x4DBF], [0x4E00, 0x9FFF], [0xFA0E, 0xFA29], [0x20000, 0x323AF]];

/** the 3-byte primary as a step count (bytes 02..FF) */
function collHanValue(string $p): int
{
    return (ord($p[0]) * 254 + ord($p[1]) - 2) * 254 + ord($p[2]) - 2;
}

/** ['base' => first primary (int), 'rank' => [cp => rank], 'lead' => [cp => root lead byte], 'runs' => [[start, len]]] */
function collHanTable(): array
{
    static $t = null;
    if ($t !== null) {
        return $t;
    }
    $root = new Collator('root');
    $val = [];
    $lead = [];
    foreach (COLL_HAN_SCAN as [$a, $b]) {
        for ($cp = $a; $cp <= $b; $cp++) {
            if (!IntlChar::isdefined($cp)) {
                continue;
            }
            $ch = IntlChar::chr($cp);
            if (Normalizer::normalize($ch, Normalizer::FORM_D) !== $ch) {
                continue;
            }
            $parts = explode("\x01", collKeyOf($root, $ch));
            if (count($parts) !== 3 || strlen($parts[0]) !== 3 || ord($parts[0][0]) < 0xFA || ord($parts[0][0]) > 0xFD
                || $parts[1] !== "\x05" || $parts[2] !== "\x05") {
                continue;
            }
            $val[$cp] = collHanValue($parts[0]);
            $lead[$cp] = ord($parts[0][0]);
        }
    }
    $base = min($val);
    $rank = [];
    foreach ($val as $cp => $v) {
        if (($v - $base) % 2 !== 0) {
            throw new RuntimeException(sprintf('coll: Han U+%04X: primary not on the step grid', $cp));
        }
        $rank[$cp] = intdiv($v - $base, 2);
    }
    $runs = [];
    $prev = -2;
    foreach ($rank as $cp => $_) {
        if ($cp === $prev + 1) {
            $runs[count($runs) - 1][1]++;
        } else {
            $runs[] = [$cp, 1];
        }
        $prev = $cp;
    }
    // the base as a primary
    $v = $base;
    $b3 = $v % 254 + 2;
    $v = intdiv($v, 254);
    $b2 = $v % 254 + 2;
    $b1 = intdiv($v, 254);
    $t = ['base' => $b1 << 24 | $b2 << 16 | $b3 << 8, 'rank' => $rank, 'lead' => $lead, 'runs' => $runs];
    fwrite(STDERR, sprintf("coll: %d Han characters in %d runs\n", count($rank), count($runs)));
    return $t;
}

/** root Han lead byte => the tailoring's lead byte, from characters the tailoring leaves alone */
function collHanLeadMap(Collator $c): array
{
    $han = collHanTable();
    $root = new Collator('root');
    $map = [];
    $tries = [];
    foreach (array_reverse($han['lead'], true) as $cp => $l) {
        if (isset($map[$l]) || ($tries[$l] = ($tries[$l] ?? 0) + 1) > 500) {
            continue;
        }
        $ch = IntlChar::chr($cp);
        $rk = explode("\x01", collKeyOf($root, $ch));
        $tk = explode("\x01", collKeyOf($c, $ch));
        if (count($tk) === 3 && strlen($tk[0]) === 3 && substr($rk[0], 1) === substr($tk[0], 1) && $rk[1] === $tk[1] && $rk[2] === $tk[2]) {
            $map[$l] = ord($tk[0][0]);
        }
    }
    return $map;
}

/** coll.h part: COLL_HAN_BASE, the runs and the nibble-coded rank deltas */
function collHanEmit(): string
{
    $han = collHanTable();
    $nib = [];
    $prev = -1;
    foreach ($han['rank'] as $r) {
        $d = $r - $prev - 1;
        $prev = $r;
        $z = $d >= 0 ? 2 * $d : -2 * $d - 1;
        if ($z < 14) {
            $nib[] = $z;
        } elseif ($z < 14 + 256) {
            array_push($nib, 14, ($z - 14) >> 4, ($z - 14) & 15);
        } else {
            array_push($nib, 15, $z >> 16 & 15, $z >> 12 & 15, $z >> 8 & 15, $z >> 4 & 15, $z & 15);
        }
    }
    if (count($nib) % 2) {
        $nib[] = 0;
    }
    $bytes = '';
    for ($i = 0; $i < count($nib); $i += 2) {
        $bytes .= chr($nib[$i] << 4 | $nib[$i + 1]);
    }
    $runs = [];
    foreach ($han['runs'] as [$s, $n]) {
        $runs[] = sprintf('0x%x,%d', $s, $n);
    }
    $o = sprintf("#define COLL_HAN_BASE 0x%08xu\n#define COLL_HAN_N %d\n#define COLL_HAN_RUNS %d\n", $han['base'], count($han['rank']), count($han['runs']));
    $o .= "/* Han code point runs (start, length) in radical-stroke rank data order */\n";
    $o .= 'static const uint32_t coll_han_runs[] = {' . implode(', ', $runs) . "};\n";
    $o .= "/* rank deltas - 1, zigzag, nibbles: 0..13; 14 + 2 nibbles (+14); 15 + 5 nibbles */\n";
    $o .= collCArray('coll_han_ranks', $bytes);
    fwrite(STDERR, sprintf("coll: Han ranks: %d bytes\n", strlen($bytes)));
    return $o;
}

/** a byte string as a little-endian uint32 array (Driver::intlExtraTables links uint32 tables) */
function collCjkArray(string $name, string $bytes, string $comment): string
{
    $len = strlen($bytes);
    $bytes .= str_repeat("\0", (4 - $len % 4) % 4);
    $w = array_values(unpack('V*', $bytes));
    $o = "/* $comment */\nconst uint32_t {$name}[] = {";
    foreach (array_chunk($w, 12) as $i => $chunk) {
        $o .= ($i ? ",\n    " : "\n    ") . implode(', ', array_map(fn ($x) => sprintf('0x%x', $x), $chunk));
    }
    return $o . "};\n#define {$name}_len $len\n";
}

function collCjkCp(int $cp): string
{
    // BMP (from U+0400): two bytes; planes 2 and 3: a plane byte (02 / 03) and two bytes
    if ($cp < 0x400) {
        throw new RuntimeException('coll: code point too small for the CJK table');
    }
    return $cp < 0x10000 ? pack('n', $cp) : chr($cp >> 16) . pack('n', $cp & 0xFFFF);
}

/**
 * coll_cjk_<zh|ja|ko>.h and coll_cjk.json
 * @param array $rootCes root elements by code point; $tail: the tailorings of genCollation
 */
function genCollCjk(string $out, string $stamp, array $rootCes, array $tail, array $compressible): void
{
    $han = collHanTable();
    $index = [];
    foreach (['zh' => ['zh', 'zh_CN'], 'ja' => ['ja', 'ja_JP'], 'ko' => ['ko', 'ko_KR']] as $id => $locales) {
        $c = new Collator($id);
        $reorder = $tail[$id]['reorder'];
        $own = [];
        $bad = 0;
        foreach ($han['rank'] as $cp => $_) {
            $ch = IntlChar::chr($cp);
            $k = collKeyOf($c, $ch);
            $rootP = substr(collPBytes(collHanPrimary($cp)), 0);
            $l = ord($rootP[0]);
            if ($k === chr($reorder !== null ? $reorder[$l] : $l) . substr($rootP, 1) . "\x01\x05\x01\x05") {
                continue;
            }
            $own[$cp] = $k;
        }
        if ($id !== 'ko') {
            // symbols the tailoring sorts among its Han characters (zh: 〇 with ling): those the tailored and root
            // elements do not give
            foreach ([[0x2E80, 0x2FDF], [0x3000, 0x303F], [0x3190, 0x319F], [0x31C0, 0x31EF]] as [$a, $b]) {
                for ($cp = $a; $cp <= $b; $cp++) {
                    $d = $tail[$id]['chars'][$cp] ?? $rootCes[$cp] ?? null;
                    if ($d === null) {
                        continue;
                    }
                    $k = collKeyOf($c, IntlChar::chr($cp));
                    $parts = explode("\x01", $k);
                    if ($k !== collKey($d, 2, 0, $reorder, $compressible) && count($parts) === 3 && strlen($parts[0]) >= 1
                        && strlen($parts[0]) <= 2 && $parts[1] === "\x05" && $parts[2] === "\x05") {
                        $own[$cp] = $k;
                    }
                }
            }
        }
        $bytes = '';
        if ($id !== 'ko') {
            // characters in primary order: code point, primary delta (byte 1..255, or 0 and the 16-bit primary)
            uasort($own, fn ($a, $b) => strcmp($a, $b));
            $bytes = pack('N', count($own));
            $prev = 0;
            foreach ($own as $cp => $k) {
                $parts = explode("\x01", $k);
                if (count($parts) !== 3 || $parts[1] !== "\x05" || $parts[2] !== "\x05" || strlen($parts[0]) < 1 || strlen($parts[0]) > 2) {
                    fwrite(STDERR, sprintf("coll: %s: U+%04X not stored (%s)\n", $id, $cp, bin2hex($k)));
                    $bad++;
                    continue;
                }
                $v = ord($parts[0][0]) << 8 | (strlen($parts[0]) === 2 ? ord($parts[0][1]) : 0);
                $d = $v - $prev;
                $prev = $v;
                $bytes .= collCjkCp($cp) . ($d >= 1 && $d <= 255 ? chr($d) : "\0" . pack('n', $v));
            }
            // the compounds of the CLDR pinyin rules (&X<重庆/庆): the first character gets a primary of its own
            // when the second follows
            $pairs = [];
            foreach ($id === 'zh' ? ['重庆', '沈阳', '藏文'] : [] as $pair) {
                $k = collKeyOf($c, $pair);
                $second = explode("\x01", collKeyOf($c, mb_substr($pair, 1)))[0];
                $parts = explode("\x01", $k);
                $p = substr($parts[0], 0, strlen($parts[0]) - strlen($second));
                if ($p . $second !== $parts[0] || strlen($p) < 1 || strlen($p) > 2 || $parts[1] !== "\x06" || $parts[2] !== "\x06") {
                    throw new RuntimeException("coll: zh: compound $pair not stored (" . bin2hex($k) . ')');
                }
                $pairs[] = collCjkCp(mb_ord(mb_substr($pair, 0, 1))) . collCjkCp(mb_ord(mb_substr($pair, 1)))
                    . pack('n', ord($p[0]) << 8 | (strlen($p) === 2 ? ord($p[1]) : 0));
            }
            $bytes .= chr(count($pairs)) . implode('', $pairs);
        } else {
            // the Hangul syllables by primary
            $syl = [];
            for ($i = 0; $i < 11172; $i++) {
                $syl[explode("\x01", collKeyOf($c, IntlChar::chr(0xAC00 + $i)))[0]] = $i;
            }
            $bytes = pack('N', count($own));
            $prevCp = 0;
            foreach ($own as $cp => $k) {
                $parts = explode("\x01", $k);
                $i = $syl[$parts[0]] ?? null;
                $found = null;
                if ($i !== null && count($parts) === 3) {
                    $ces = [];
                    foreach (collJamo($i) as $j) {
                        $ces = array_merge($ces, $tail['ko']['chars'][$j] ?? $rootCes[$j]);
                    }
                    $n = count($ces) - 1;
                    foreach ([substr($parts[1], -2), substr($parts[1], -1)] as $sb) {
                        $s = strlen($sb) === 2 ? ord($sb[0]) << 8 | ord($sb[1]) : ord($sb) << 8;
                        foreach ([null, substr($parts[2], -2), substr($parts[2], -1)] as $tb) {
                            $t = $tb === null ? $ces[$n][2] : (strlen($tb) === 2 ? ord($tb[0]) << 8 | ord($tb[1]) : ord($tb) << 8);
                            $try = $ces;
                            $try[$n][1] = $s;
                            $try[$n][2] = $t;
                            if (collKey($try, 2, 0, $reorder, $compressible) === $k) {
                                $found = [$s, $t === $ces[$n][2] ? null : $t];
                                break 2;
                            }
                        }
                    }
                }
                if ($found === null) {
                    fwrite(STDERR, sprintf("coll: ko: U+%04X not stored (%s)\n", $cp, bin2hex($k)));
                    $bad++;
                    continue;
                }
                // code point delta (varint), syllable index (| 0x8000: a tertiary follows), secondary
                $delta = $cp - $prevCp;
                $prevCp = $cp;
                while ($delta >= 0x80) {
                    $bytes .= chr(($delta & 0x7F) | 0x80);
                    $delta >>= 7;
                }
                $bytes .= chr($delta) . pack('n', $i | ($found[1] !== null ? 0x8000 : 0)) . pack('n', $found[0])
                    . ($found[1] !== null ? pack('n', $found[1]) : '');
            }
        }
        if ($bad) {
            throw new RuntimeException("coll: $id: $bad Han characters not stored");
        }
        fwrite(STDERR, sprintf("coll: %s: %d Han characters, %d bytes\n", $id, count($own), strlen($bytes)));
        $h = "$stamp\n/* the Han collation of $id (tools/gen-intl/coll_cjk.php; linked with the locale: Driver::intlExtraTables) */\n";
        $h .= collCjkArray("phpn_coll_cjk_$id", $bytes, $id === 'ko' ? 'Hanja: cp delta, syllable, secondary, tertiary' : 'characters in primary order: cp, primary delta');
        file_put_contents("$out/coll_cjk_$id.h", $h);
        $index[$id] = $locales;
    }
    file_put_contents("$out/coll_cjk.json", json_encode($index, JSON_PRETTY_PRINT) . "\n");
}

/** the root primary of a Han character */
function collHanPrimary(int $cp): int
{
    $han = collHanTable();
    $v = collHanValue(collPBytes($han['base'])) + 2 * $han['rank'][$cp];
    $b3 = $v % 254 + 2;
    $v = intdiv($v, 254);
    $b2 = $v % 254 + 2;
    return intdiv($v, 254) << 24 | $b2 << 16 | $b3 << 8;
}

/** the conjoining jamo of a Hangul syllable (index from U+AC00) */
function collJamo(int $i): array
{
    $j = [0x1100 + intdiv($i, 588), 0x1161 + intdiv($i % 588, 28)];
    if ($i % 28) {
        $j[] = 0x11A7 + $i % 28;
    }
    return $j;
}
