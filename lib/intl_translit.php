<?php
// phpn: Transliterator without ICU (docs/language/intl.md). Script transliterators (Cyrillic-Latin, uz_Cyrl-uz_Latn,
// Latin-ASCII, Any-Latin, ...) use the tables of runtime/intl/translit.h (learned from ICU by tools/gen-intl.php:
// single characters and pairs, at the start of a word and inside one); case mapping, normalization, Remove, Hex
// and Hiragana/Katakana are computed. Compound ids ("Any-Latin; Latin-ASCII; Lower()") and filters ("[:Mn:] Remove")
// work; createFromRules() takes plain "a > b;" rules and "::Id;" steps.

final class __IntlTr
{
    /** ids => [kind, arg]; the inverse of each */
    public const SIMPLE = [
        'any-null' => ['Any-Null', 'null', 'Any-Null'], 'null' => ['Null', 'null', 'Null'],
        'any-remove' => ['Any-Remove', 'remove', 'Any-Null'], 'remove' => ['Remove', 'remove', 'Null'],
        'any-lower' => ['Any-Lower', 'lower', 'Any-Upper'], 'lower' => ['Lower', 'lower', 'Upper'],
        'any-upper' => ['Any-Upper', 'upper', 'Any-Lower'], 'upper' => ['Upper', 'upper', 'Lower'],
        'any-title' => ['Any-Title', 'title', 'Any-Lower'], 'title' => ['Title', 'title', 'Lower'],
        'any-nfd' => ['Any-NFD', 'nfd', 'Any-NFC'], 'nfd' => ['NFD', 'nfd', 'NFC'],
        'any-nfc' => ['Any-NFC', 'nfc', 'Any-NFD'], 'nfc' => ['NFC', 'nfc', 'NFD'],
        'any-nfkd' => ['Any-NFKD', 'nfkd', 'Any-NFKC'], 'nfkd' => ['NFKD', 'nfkd', 'NFKC'],
        'any-nfkc' => ['Any-NFKC', 'nfkc', 'Any-NFKD'], 'nfkc' => ['NFKC', 'nfkc', 'NFKD'],
        'any-fcd' => ['Any-FCD', 'nfd', 'Any-FCD'], 'fcd' => ['FCD', 'nfd', 'FCD'],
        'any-fcc' => ['Any-FCC', 'nfc', 'Any-FCC'], 'fcc' => ['FCC', 'nfc', 'FCC'],
        'any-hex' => ['Any-Hex', 'hex', 'Hex-Any'], 'hex' => ['Hex', 'hex', 'Hex-Any'], 'hex-any' => ['Hex-Any', 'unhex', 'Any-Hex'],
        'any-latin' => ['Any-Latin', 'latin', 'Any-Null'], 'any-latn' => ['Any-Latn', 'latin', 'Any-Null'],
        'latin-ascii' => ['Latin-ASCII', 'table:Latin-ASCII', 'ASCII-Latin'], 'ascii-latin' => ['ASCII-Latin', 'null', 'Latin-ASCII'],
        'cyrillic-latin' => ['Cyrillic-Latin', 'table:Cyrillic-Latin', 'Latin-Cyrillic'],
        'latin-cyrillic' => ['Latin-Cyrillic', 'table:Latin-Cyrillic', 'Cyrillic-Latin'],
        'uz_cyrl-uz_latn' => ['uz_Cyrl-uz_Latn', 'table:uz_Cyrl-uz_Latn', 'uz_Latn-uz_Cyrl'],
        'uz_latn-uz_cyrl' => ['uz_Latn-uz_Cyrl', 'table:uz_Latn-uz_Cyrl', 'uz_Cyrl-uz_Latn'],
        'greek-latin' => ['Greek-Latin', 'script:Greek', 'Latin-Greek'],
        'arabic-latin' => ['Arabic-Latin', 'script:Arabic', 'Latin-Arabic'],
        'hebrew-latin' => ['Hebrew-Latin', 'script:Hebrew', 'Latin-Hebrew'],
        'armenian-latin' => ['Armenian-Latin', 'script:Armenian', 'Latin-Armenian'],
        'georgian-latin' => ['Georgian-Latin', 'script:Georgian', 'Latin-Georgian'],
        'hiragana-latin' => ['Hiragana-Latin', 'script:Hiragana', 'Latin-Hiragana'],
        'katakana-latin' => ['Katakana-Latin', 'script:Katakana', 'Latin-Katakana'],
        'hangul-latin' => ['Hangul-Latin', 'script:Hangul', 'Latin-Hangul'],
        'han-latin' => ['Han-Latin', 'han', null],
        'thai-latin' => ['Thai-Latin', 'script:Thai', 'Latin-Thai'],
        'devanagari-latin' => ['Devanagari-Latin', 'script:Devanagari', 'Latin-Devanagari'],
        'hiragana-katakana' => ['Hiragana-Katakana', 'hira2kata', 'Katakana-Hiragana'],
        'katakana-hiragana' => ['Katakana-Hiragana', 'kata2hira', 'Hiragana-Katakana'],
        // the inverses of the script transliterators: not implemented (they leave the text as it is)
        'latin-greek' => ['Latin-Greek', 'null', 'Greek-Latin'], 'latin-arabic' => ['Latin-Arabic', 'null', 'Arabic-Latin'],
        'latin-hebrew' => ['Latin-Hebrew', 'null', 'Hebrew-Latin'], 'latin-armenian' => ['Latin-Armenian', 'null', 'Armenian-Latin'],
        'latin-georgian' => ['Latin-Georgian', 'null', 'Georgian-Latin'], 'latin-hiragana' => ['Latin-Hiragana', 'null', 'Hiragana-Latin'],
        'latin-katakana' => ['Latin-Katakana', 'null', 'Katakana-Latin'], 'latin-hangul' => ['Latin-Hangul', 'null', 'Hangul-Latin'],
        'latin-thai' => ['Latin-Thai', 'null', 'Thai-Latin'], 'latin-devanagari' => ['Latin-Devanagari', 'null', 'Devanagari-Latin'],
    ];
    /** script => table of runtime/intl/translit.h */
    private const SCRIPT_TABLE = ['Cyrillic' => 'Cyrillic-Latin', 'Greek' => 'Greek-Latin', 'Arabic' => 'Arabic-Latin',
        'Hebrew' => 'Hebrew-Latin', 'Armenian' => 'Armenian-Latin', 'Georgian' => 'Georgian-Latin', 'Hiragana' => 'Hiragana-Latin',
        'Katakana' => 'Katakana-Latin', 'Hangul' => 'Jamo-Latin', 'Thai' => 'Thai-Latin', 'Devanagari' => 'Devanagari-Latin'];
    private const SCRIPTS = [[0x0370, 0x03FF, 'Greek'], [0x0400, 0x052F, 'Cyrillic'], [0x0530, 0x058F, 'Armenian'],
        [0x0590, 0x05FF, 'Hebrew'], [0x0600, 0x06FF, 'Arabic'], [0x0750, 0x077F, 'Arabic'], [0x08A0, 0x08FF, 'Arabic'],
        [0x0900, 0x097F, 'Devanagari'], [0x0E00, 0x0E7F, 'Thai'], [0x10A0, 0x10FF, 'Georgian'], [0x1100, 0x11FF, 'Hangul'],
        [0x1C80, 0x1C8F, 'Cyrillic'], [0x1F00, 0x1FFF, 'Greek'], [0x2DE0, 0x2DFF, 'Cyrillic'], [0x3041, 0x309F, 'Hiragana'],
        [0x30A0, 0x30FF, 'Katakana'], [0x3130, 0x318F, 'Hangul'], [0x31F0, 0x31FF, 'Katakana'], [0x3400, 0x4DBF, 'Han'],
        [0x4E00, 0x9FFF, 'Han'], [0xA640, 0xA69F, 'Cyrillic'], [0xAC00, 0xD7A3, 'Hangul'], [0xF900, 0xFAFF, 'Han'],
        [0xFB1D, 0xFB4F, 'Hebrew'], [0xFB50, 0xFDFF, 'Arabic'], [0xFE70, 0xFEFF, 'Arabic'], [0xFF66, 0xFF9F, 'Katakana']];
    private static array $tables = [];

    public static function table(string $name): array
    {
        if (!isset(self::$tables[$name])) {
            $t = [];
            foreach (explode("\x1E", (string)__tr_data($name)) as $e) {
                if ($e !== '') {
                    [$k, $v] = explode("\x1F", $e, 2);
                    $t[$k] = $v;
                }
            }
            self::$tables[$name] = $t;
        }
        return self::$tables[$name];
    }

    public static function gc(string $c): int
    {
        return __uni_prop(mb_ord($c, 'UTF-8')) & 31;
    }

    /** letters and marks (the start of a word is after anything else) */
    public static function isWordChar(string $c): bool
    {
        $g = self::gc($c);
        return $g >= 1 && $g <= 8;
    }

    public static function script(string $c): string
    {
        $cp = mb_ord($c, 'UTF-8');
        if ($cp < 0x0370) {
            return ($cp >= 0x300 && $cp < 0x370) ? 'Inherited' : 'Latin';
        }
        foreach (self::SCRIPTS as [$a, $b, $s]) {
            if ($cp >= $a && $cp <= $b) {
                return $s;
            }
        }
        $g = self::gc($c);
        return ($g >= 6 && $g <= 8) ? 'Inherited' : (($g >= 1 && $g <= 5) ? 'Latin' : 'Common');
    }

    /** a table over the characters $cps[$from..$to) (the characters before $from are the context) */
    public static function applyTable(array $tab, array $cps, int $from, int $to): string
    {
        $o = '';
        for ($i = $from; $i < $to;) {
            $word = $i === 0 || !self::isWordChar($cps[$i - 1]);
            foreach ([2, 1] as $len) {
                if ($i + $len > $to) {
                    continue;
                }
                $key = $len === 2 ? $cps[$i] . $cps[$i + 1] : $cps[$i];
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
                break;
            }
        }
        return $o;
    }

    /** a script transliterator on a run of text */
    public static function scriptRun(string $script, array $cps, int $from, int $to, bool $any): string
    {
        if ($script === 'Han') {
            return self::han($cps, $from, $to, $any);
        }
        if ($script === 'Katakana') {
            $punct = self::table('Han-Punct');
            for ($k = $from; $k < $to; $k++) {
                $cps[$k] = $punct[$cps[$k]] ?? $cps[$k];
            }
        }
        $name = self::SCRIPT_TABLE[$script] ?? null;
        if ($name === null) {
            return implode('', array_slice($cps, $from, $to - $from));
        }
        if ($script === 'Greek' || $script === 'Hangul') {
            $pre = array_slice($cps, 0, $from);
            $run = preg_split('//u', (string)__uni_norm(implode('', array_slice($cps, $from, $to - $from)), 0), -1, PREG_SPLIT_NO_EMPTY);
            $all = array_merge($pre, $run);
            return (string)__uni_norm(self::applyTable(self::table($name), $all, count($pre), count($all)), 2);
        }
        return self::applyTable(self::table($name), $cps, $from, $to);
    }

    /** Han-Latin: readings separated by spaces from letters around them */
    public static function han(array $cps, int $from, int $to, bool $any): string
    {
        $o = '';
        $punct = self::table('Han-Punct');
        for ($i = $from; $i < $to; $i++) {
            $c = $cps[$i];
            $cp = mb_ord($c, 'UTF-8');
            $r = __tr_han($cp);
            if ($r === '') {
                $o .= $punct[$c] ?? $c;
                continue;
            }
            if ($i > 0 && !preg_match('/^\s$/u', $cps[$i - 1])) {
                $o .= ' ';
            }
            $o .= $r;
            if (!$any && $i + 1 < count($cps) && $i + 1 === $to && self::isWordChar($cps[$i + 1]) && self::script($cps[$i + 1]) !== 'Han') {
                $o .= ' ';
            }
        }
        return $o;
    }

    /** Any-Latin: each script run through its transliterator (common characters join the run before them) */
    public static function anyLatin(array $cps): string
    {
        $o = '';
        $n = count($cps);
        $i = 0;
        while ($i < $n) {
            $s = self::script($cps[$i]);
            $j = $i + 1;
            while ($j < $n) {
                $t = self::script($cps[$j]);
                if ($t !== $s && $t !== 'Common' && $t !== 'Inherited') {
                    break;
                }
                $j++;
            }
            $o .= in_array($s, ['Latin', 'Common', 'Inherited'], true) ? implode('', array_slice($cps, $i, $j - $i)) : self::scriptRun($s, $cps, $i, $j, true);
            $i = $j;
        }
        return $o;
    }

    /** halfwidth katakana to fullwidth */
    public static function fullKana(string $s): string
    {
        return (string)preg_replace_callback('/[\x{FF66}-\x{FF9D}][\x{FF9E}\x{FF9F}]?/u', fn ($m) => (string)__uni_norm($m[0], 3), $s);
    }

    /** katakana to hiragana; the long vowel mark becomes the vowel before it */
    public static function kataToHira(string $s): string
    {
        $o = '';
        $last = '';
        foreach (preg_split('//u', $s, -1, PREG_SPLIT_NO_EMPTY) as $c) {
            $cp = mb_ord($c, 'UTF-8');
            if (($cp >= 0x30A1 && $cp <= 0x30F6) || $cp === 0x30FD || $cp === 0x30FE) {
                $c = mb_chr($cp - 0x60, 'UTF-8');
            } elseif ($cp === 0x30FC && $last !== '') {
                $v = substr(self::table('Hiragana-Latin')[$last] ?? '', -1);
                $c = ['a' => 'あ', 'i' => 'い', 'u' => 'う', 'e' => 'え', 'o' => 'お'][$v] ?? $c;
            }
            $o .= $c;
            $last = $c;
        }
        return $o;
    }

    public static function title(string $s): string
    {
        $cps = preg_split('//u', $s, -1, PREG_SPLIT_NO_EMPTY);
        $o = '';
        $inWord = false;
        foreach ($cps as $c) {
            $g = self::gc($c);
            $cased = ($g >= 1 && $g <= 3) || __uni_case($c, 0) !== __uni_case($c, 1);
            $ignorable = $g === 6 || $g === 7 || $g === 4 || $g === 16 || $g === 26 || in_array($c, ["'", '’', '.', ':', '·', '‘'], true);
            if ($cased) {
                $o .= $inWord ? __uni_case($c, 0) : __uni_case($c, 2);
                $inWord = true;
            } else {
                $o .= $c;
                if (!$ignorable) {
                    $inWord = false;
                }
            }
        }
        return $o;
    }

    public static function hex(string $s): string
    {
        $o = '';
        foreach (preg_split('//u', $s, -1, PREG_SPLIT_NO_EMPTY) as $c) {
            $cp = mb_ord($c, 'UTF-8');
            if ($cp > 0xFFFF) {
                $cp -= 0x10000;
                $o .= sprintf('\\u%04X\\u%04X', 0xD800 | ($cp >> 10), 0xDC00 | ($cp & 0x3FF));
            } else {
                $o .= sprintf('\\u%04X', $cp);
            }
        }
        return $o;
    }

    public static function unhex(string $s): string
    {
        $s = preg_replace_callback('/\\\\u([dD][89abAB][0-9a-fA-F]{2})\\\\u([dD][c-fC-F][0-9a-fA-F]{2})/', fn ($m) => mb_chr(0x10000 + ((hexdec($m[1]) - 0xD800) << 10) + (hexdec($m[2]) - 0xDC00), 'UTF-8'), $s);
        return (string)preg_replace_callback('/\\\\[uU]\{?([0-9a-fA-F]{4,6})\}?|&#x([0-9a-fA-F]+);|U\+([0-9a-fA-F]{4,6})/', function ($m) {
            $h = $m[1] !== '' ? $m[1] : ($m[2] ?? '') . ($m[3] ?? '');
            $cp = hexdec($h);
            return $cp <= 0x10FFFF && ($cp < 0xD800 || $cp > 0xDFFF) ? mb_chr((int)$cp, 'UTF-8') : $m[0];
        }, $s);
    }

    /** one step on a string (filter: the characters it applies to) */
    public static function step(string $kind, string $s, ?__IntlUSet $filter): string
    {
        if ($filter !== null) {
            // runs of characters in the filter are transformed, the rest is kept
            $o = '';
            $run = '';
            $in = null;
            foreach (preg_split('//u', $s, -1, PREG_SPLIT_NO_EMPTY) as $c) {
                $m = $filter->has(mb_ord($c, 'UTF-8'));
                if ($in !== null && $m !== $in) {
                    $o .= $in ? self::step($kind, $run, null) : $run;
                    $run = '';
                }
                $in = $m;
                $run .= $c;
            }
            if ($run !== '') {
                $o .= $in ? self::step($kind, $run, null) : $run;
            }
            return $o;
        }
        if (str_starts_with($kind, 'table:')) {
            $name = substr($kind, 6);
            // Latin-Cyrillic and uz_Latn-uz_Cyrl work on NFD
            $nfd = $name === 'Latin-Cyrillic' || $name === 'uz_Latn-uz_Cyrl';
            $cps = preg_split('//u', $nfd ? (string)__uni_norm($s, 0) : $s, -1, PREG_SPLIT_NO_EMPTY);
            $r = self::applyTable(self::table($name), $cps, 0, count($cps));
            return $nfd ? (string)__uni_norm($r, 2) : $r;
        }
        if (str_starts_with($kind, 'script:')) {
            $script = substr($kind, 7);
            // Han-Latin also converts the CJK punctuation
            $punct = $script === 'Han' || $script === 'Katakana' ? self::table('Han-Punct') : [];
            $is = fn (string $c) => self::script($c) === $script || isset($punct[$c]);
            $cps = preg_split('//u', $s, -1, PREG_SPLIT_NO_EMPTY);
            $o = '';
            $n = count($cps);
            for ($i = 0; $i < $n;) {
                $j = $i;
                $mine = $is($cps[$i]);
                while ($j < $n && ($is($cps[$j]) || ($mine && self::script($cps[$j]) === 'Inherited')) === $mine) {
                    $j++;
                }
                $j = max($j, $i + 1);
                $o .= $mine ? self::scriptRun($script, $cps, $i, $j, false) : implode('', array_slice($cps, $i, $j - $i));
                $i = $j;
            }
            return $o;
        }
        if (str_starts_with($kind, 'rules:')) {
            return __IntlTrRules::apply((int)substr($kind, 6), $s);
        }
        return match ($kind) {
            'null' => $s,
            'remove' => '',
            'lower' => __uni_case($s, 0),
            'upper' => __uni_case($s, 1),
            'title' => self::title($s),
            'nfd' => (string)__uni_norm($s, 0),
            'nfkd' => (string)__uni_norm($s, 1),
            'nfc' => (string)__uni_norm($s, 2),
            'nfkc' => (string)__uni_norm($s, 3),
            'hex' => self::hex($s),
            'unhex' => self::unhex($s),
            'latin' => self::anyLatin(preg_split('//u', $s, -1, PREG_SPLIT_NO_EMPTY)),
            'han' => self::step('script:Han', $s, null),
            'hira2kata' => (string)preg_replace_callback('/[\x{3041}-\x{3096}\x{309D}\x{309E}]/u', fn ($m) => mb_chr(mb_ord($m[0], 'UTF-8') + 0x60, 'UTF-8'), self::fullKana($s)),
            'kata2hira' => self::kataToHira(self::fullKana($s)),
            default => $s,
        };
    }

    /**
     * a compound id: [normalized id, steps [[kind, filter, element id, inverse element id]], global filter] or null;
     * $reverse builds the inverse
     */
    public static function parse(string $id, bool $reverse): ?array
    {
        $parts = [];
        $depth = 0;
        $cur = '';
        for ($i = 0; $i < strlen($id); $i++) {
            $c = $id[$i];
            if ($c === '[') {
                $depth++;
            } elseif ($c === ']') {
                $depth--;
            } elseif ($c === '\\' && $i + 1 < strlen($id)) {
                $cur .= $c . $id[++$i];
                continue;
            }
            if ($c === ';' && $depth === 0) {
                $parts[] = trim($cur);
                $cur = '';
                continue;
            }
            $cur .= $c;
        }
        $parts[] = trim($cur);
        while ($parts && end($parts) === '') {
            array_pop($parts);
        }
        if (!$parts) {
            return null;
        }
        $global = null;
        $globalText = null;
        $steps = [];
        foreach ($parts as $k => $p) {
            if ($p === '') {
                return null;
            }
            $filter = null;
            $filterText = '';
            if ($p[0] === '[') {
                $end = __IntlUSet::end($p, 0);
                if ($end < 0) {
                    return null;
                }
                $filterText = substr($p, 0, $end);
                $filter = __IntlUSet::parse($filterText);
                if ($filter === null) {
                    return null;
                }
                $p = trim(substr($p, $end));
                if ($p === '' && $k === 0) {
                    $global = $filter;
                    $globalText = $filterText;
                    continue;
                }
            }
            // Fwd(Inv) forms: "Lower()" = Lower one way, nothing back
            $fwd = $p;
            $inv = null;
            if (preg_match('/^([^()]*)\(([^()]*)\)$/', $p, $m)) {
                $fwd = trim($m[1]);
                $inv = trim($m[2]);
            }
            $use = $reverse ? ($inv ?? self::inverseName($fwd)) : $fwd;
            if ($use === null) {
                return null;
            }
            $kind = 'null';
            $name = $use;
            if ($use !== '') {
                $e = self::SIMPLE[strtolower($use)] ?? self::SIMPLE['any-' . strtolower($use)] ?? null;
                if ($e === null) {
                    return null;
                }
                $kind = $e[1];
                $name = strtolower($use) === strtolower($e[0]) ? $e[0] : $use;
            }
            if ($inv !== null) {
                // keep the parenthesized form in the id
                $text = $reverse ? ($inv === '' ? '' : $inv) . '(' . $fwd . ')' : $fwd . '(' . $inv . ')';
                if ($reverse && $inv === '') {
                    $text = '(' . $fwd . ')';
                }
            } else {
                $text = $name;
            }
            if ($reverse && $filterText !== '' && $kind === 'remove') {
                $kind = 'null';
            }
            $stepText = ($filterText !== '' ? $filterText . ' ' : '') . $text;
            if ($reverse && $filterText !== '' && $inv === null) {
                $stepText = $filterText . ' ' . self::inverseName($fwd);
            }
            $steps[] = [$kind, $filter, $stepText];
        }
        if ($reverse) {
            $steps = array_reverse($steps);
        }
        $ids = array_map(fn ($s) => $s[2], $steps);
        if ($globalText !== null) {
            array_unshift($ids, $globalText);
        }
        return [implode(';', $ids), $steps, $global];
    }

    public static function inverseName(string $id): ?string
    {
        if ($id === '') {
            return '';
        }
        $e = self::SIMPLE[strtolower($id)] ?? self::SIMPLE['any-' . strtolower($id)] ?? null;
        if ($e === null) {
            return null;
        }
        if (strtolower($id) === 'remove' || strtolower($id) === 'any-remove') {
            return str_starts_with(strtolower($id), 'any-') ? 'Any-Null' : 'Null';
        }
        return $e[2];
    }

    public static function ids(): array
    {
        $o = [];
        foreach (self::SIMPLE as $e) {
            if (str_contains($e[0], '-')) {
                $o[] = $e[0];
            }
        }
        return $o;
    }
}

/** a UnicodeSet: [a-z], [^...], [:Lu:], [:^Latin:], \p{L}, A, unions of nested sets */
final class __IntlUSet
{
    private const GC = ['cn' => [0], 'lu' => [1], 'll' => [2], 'lt' => [3], 'lm' => [4], 'lo' => [5], 'mn' => [6], 'me' => [7],
        'mc' => [8], 'nd' => [9], 'nl' => [10], 'no' => [11], 'zs' => [12], 'zl' => [13], 'zp' => [14], 'cc' => [15], 'cf' => [16],
        'co' => [17], 'cs' => [18], 'pd' => [19], 'ps' => [20], 'pe' => [21], 'pc' => [22], 'po' => [23], 'sm' => [24], 'sc' => [25],
        'sk' => [26], 'so' => [27], 'pi' => [28], 'pf' => [29], 'l' => [1, 2, 3, 4, 5], 'lc' => [1, 2, 3], 'm' => [6, 7, 8],
        'n' => [9, 10, 11], 'z' => [12, 13, 14], 'c' => [0, 15, 16, 17, 18], 'p' => [19, 20, 21, 22, 23, 28, 29], 's' => [24, 25, 26, 27],
        'letter' => [1, 2, 3, 4, 5], 'uppercaseletter' => [1], 'lowercaseletter' => [2], 'titlecaseletter' => [3], 'modifierletter' => [4],
        'otherletter' => [5], 'mark' => [6, 7, 8], 'nonspacingmark' => [6], 'enclosingmark' => [7], 'spacingmark' => [8],
        'number' => [9, 10, 11], 'decimalnumber' => [9], 'digit' => [9], 'punctuation' => [19, 20, 21, 22, 23, 28, 29],
        'symbol' => [24, 25, 26, 27], 'separator' => [12, 13, 14], 'spaceseparator' => [12], 'control' => [15], 'format' => [16],
        'other' => [0, 15, 16, 17, 18], 'unassigned' => [0], 'dashpunctuation' => [19], 'mathsymbol' => [24], 'currencysymbol' => [25]];
    private const SCRIPT_ALIAS = ['latn' => 'Latin', 'cyrl' => 'Cyrillic', 'grek' => 'Greek', 'arab' => 'Arabic', 'hebr' => 'Hebrew',
        'armn' => 'Armenian', 'geor' => 'Georgian', 'hira' => 'Hiragana', 'kana' => 'Katakana', 'hang' => 'Hangul', 'hani' => 'Han',
        'thai' => 'Thai', 'deva' => 'Devanagari'];

    /** [ranges [[a, b]], predicates [fn(int): bool]], negated */
    private array $ranges = [];
    private array $preds = [];
    private bool $neg = false;

    public function has(int $cp): bool
    {
        $in = false;
        foreach ($this->ranges as [$a, $b]) {
            if ($cp >= $a && $cp <= $b) {
                $in = true;
                break;
            }
        }
        if (!$in) {
            foreach ($this->preds as $p) {
                if ($p($cp)) {
                    $in = true;
                    break;
                }
            }
        }
        return $in !== $this->neg;
    }

    /** the end (exclusive) of the set that starts at $i, -1 if unbalanced */
    public static function end(string $s, int $i): int
    {
        $depth = 0;
        for ($n = strlen($s); $i < $n; $i++) {
            if ($s[$i] === '\\') {
                $i++;
            } elseif ($s[$i] === '[') {
                $depth++;
            } elseif ($s[$i] === ']') {
                if (--$depth === 0) {
                    return $i + 1;
                }
            }
        }
        return -1;
    }

    public static function parse(string $text): ?__IntlUSet
    {
        $set = new __IntlUSet();
        $text = trim($text);
        if (preg_match('/^\[:(\^?)([^:\]]+):\]$/', $text, $m) || preg_match('/^\\\\([pP])\{([^}]+)\}$/', $text, $m)) {
            $neg = $m[1] === '^' || $m[1] === 'P';
            $p = self::prop($m[2]);
            if ($p === null) {
                return null;
            }
            $set->preds[] = $p;
            $set->neg = $neg;
            return $set;
        }
        if ($text === '' || $text[0] !== '[' || substr($text, -1) !== ']') {
            return null;
        }
        $body = substr($text, 1, -1);
        if ($body !== '' && $body[0] === '^') {
            $set->neg = true;
            $body = substr($body, 1);
        }
        $chars = preg_split('//u', $body, -1, PREG_SPLIT_NO_EMPTY);
        $n = count($chars);
        $prev = null;
        for ($i = 0; $i < $n; $i++) {
            $c = $chars[$i];
            if ($c === '[' || ($c === '\\' && $i + 1 < $n && ($chars[$i + 1] === 'p' || $chars[$i + 1] === 'P'))) {
                // a nested set or property
                $rest = implode('', array_slice($chars, $i));
                $len = $c === '[' ? self::end($rest, 0) : strpos($rest, '}') + 1;
                if ($len <= 0) {
                    return null;
                }
                $sub = self::parse(substr($rest, 0, $len));
                if ($sub === null) {
                    return null;
                }
                $set->preds[] = fn (int $cp) => $sub->has($cp);
                $i += mb_strlen(substr($rest, 0, $len), 'UTF-8') - 1;
                $prev = null;
                continue;
            }
            if ($c === ' ') {
                continue;
            }
            if ($c === '-' && $prev !== null && $i + 1 < $n) {
                [$to, $i] = self::char($chars, $i + 1);
                $set->ranges[] = [$prev, $to];
                $prev = null;
                continue;
            }
            [$cp, $i] = self::char($chars, $i);
            $set->ranges[] = [$cp, $cp];
            $prev = $cp;
        }
        return $set;
    }

    /** a literal character (escapes \uXXXX, \x{...}, \c) at $i: [code point, last index] */
    private static function char(array $chars, int $i): array
    {
        if ($chars[$i] === '\\' && $i + 1 < count($chars)) {
            if ($chars[$i + 1] === 'u' && $i + 5 < count($chars)) {
                return [hexdec(implode('', array_slice($chars, $i + 2, 4))), $i + 5];
            }
            return [mb_ord($chars[$i + 1], 'UTF-8'), $i + 1];
        }
        return [mb_ord($chars[$i], 'UTF-8'), $i];
    }

    private static function prop(string $name): ?Closure
    {
        $key = strtolower(str_replace([' ', '_', '-'], '', $name));
        if (str_contains($key, '=')) {
            [$k, $v] = explode('=', $key, 2);
            if ($k === 'script' || $k === 'sc') {
                $key = $v;
            } elseif ($k === 'gc' || $k === 'generalcategory') {
                $key = $v;
            }
        }
        if (isset(self::GC[$key])) {
            $g = self::GC[$key];
            return fn (int $cp) => in_array(__uni_prop($cp) & 31, $g, true);
        }
        if ($key === 'any') {
            return fn (int $cp) => true;
        }
        if ($key === 'ascii') {
            return fn (int $cp) => $cp < 0x80;
        }
        $script = self::SCRIPT_ALIAS[$key] ?? null;
        foreach (['Latin', 'Cyrillic', 'Greek', 'Arabic', 'Hebrew', 'Armenian', 'Georgian', 'Hiragana', 'Katakana', 'Hangul', 'Han', 'Thai', 'Devanagari', 'Common', 'Inherited'] as $s) {
            if (strtolower($s) === $key) {
                $script = $s;
            }
        }
        if ($script === null) {
            return null;
        }
        return function (int $cp) use ($script): bool {
            $s = __IntlTr::script(mb_chr($cp, 'UTF-8'));
            if ($script === 'Latin') {
                $g = __uni_prop($cp) & 31;
                return $s === 'Latin' && $g >= 1 && $g <= 5 || ($cp >= 0x2B0 && $cp <= 0x2B8);
            }
            return $s === $script;
        };
    }
}

/** createFromRules(): ordered rules "a > b;" (first match wins), "::Id;" steps between rule groups */
final class __IntlTrRules
{
    public static array $sets = [];

    /** the parsed rules: [steps (as __IntlTr::parse steps), error offset or -1] */
    public static function compile(string $rules, bool $reverse): array
    {
        $steps = [];
        $group = [];
        $flush = function () use (&$group, &$steps) {
            if ($group) {
                self::$sets[] = $group;
                $steps[] = ['rules:' . (count(self::$sets) - 1), null, ''];
                $group = [];
            }
        };
        $stmts = self::split($rules);
        foreach ($stmts as [$off, $stmt]) {
            $off += strlen($stmt) - strlen(ltrim($stmt));
            $stmt = trim($stmt);
            if ($stmt === '') {
                continue;
            }
            if (str_starts_with($stmt, '::')) {
                $flush();
                $p = __IntlTr::parse(trim(substr($stmt, 2)), $reverse);
                if ($p === null) {
                    return [[], $off];
                }
                $steps = array_merge($steps, $p[1]);
                continue;
            }
            if (!preg_match('/^(.*?)\s*(<>|→|←|↔|>|<)\s*(.*)$/su', $stmt, $m)) {
                return [[], $off];
            }
            $op = $m[2];
            $lhs = $m[1];
            $rhs = $m[3];
            if ($reverse) {
                [$lhs, $rhs] = [$rhs, $lhs];
                $op = match ($op) { '>' , '→' => '<', '<', '←' => '>', default => '<>' };
            }
            if ($op === '<' || $op === '←') {
                continue;
            }
            $from = self::literal($lhs);
            $to = self::literal($rhs);
            if ($from === null || $to === null) {
                return [[], $off];
            }
            $group[] = [$from, $to];
        }
        $flush();
        return [$steps, -1];
    }

    /** statements split at ";" outside quotes and sets: [[offset, text]] */
    private static function split(string $r): array
    {
        $out = [];
        $cur = '';
        $start = 0;
        $q = false;
        $depth = 0;
        for ($i = 0, $n = strlen($r); $i < $n; $i++) {
            $c = $r[$i];
            if ($c === '\\' && $i + 1 < $n) {
                $cur .= $c . $r[++$i];
                continue;
            }
            if ($c === "'") {
                $q = !$q;
            } elseif (!$q && $c === '[') {
                $depth++;
            } elseif (!$q && $c === ']') {
                $depth--;
            } elseif (!$q && $depth === 0 && $c === '#') {
                while ($i < $n && $r[$i] !== "\n") {
                    $i++;
                }
                continue;
            }
            if (!$q && $depth === 0 && $c === ';') {
                $out[] = [$start, $cur];
                $cur = '';
                $start = $i + 1;
                continue;
            }
            $cur .= $c;
        }
        if (trim($cur) !== '') {
            $out[] = [$start, $cur];
        }
        return $out;
    }

    /** a rule side: literal text with quotes and escapes, or a set [..] (a __IntlUSet); null if not supported */
    private static function literal(string $s): string|__IntlUSet|null
    {
        $s = trim($s);
        if ($s !== '' && $s[0] === '[') {
            return __IntlUSet::parse($s);
        }
        $o = '';
        for ($i = 0, $n = strlen($s); $i < $n; $i++) {
            $c = $s[$i];
            if ($c === "'") {
                $j = strpos($s, "'", $i + 1);
                if ($j === false) {
                    return null;
                }
                $o .= $j === $i + 1 ? "'" : substr($s, $i + 1, $j - $i - 1);
                $i = $j;
            } elseif ($c === '\\' && $i + 1 < $n) {
                if ($s[$i + 1] === 'u' && preg_match('/^[0-9a-fA-F]{4}/', substr($s, $i + 2), $m)) {
                    $o .= mb_chr((int)hexdec($m[0]), 'UTF-8');
                    $i += 5;
                } else {
                    $o .= $s[++$i];
                }
            } elseif ($c === ' ' || $c === "\t" || $c === "\n" || $c === "\r") {
                continue;
            } elseif (in_array($c, ['{', '}', '|', '$', '[', ']', '(', ')', '*', '+', '?', '^', '@'], true)) {
                return null;
            } else {
                $o .= $c;
            }
        }
        return $o;
    }

    public static function apply(int $set, string $s): string
    {
        $rules = self::$sets[$set];
        $o = '';
        $n = strlen($s);
        for ($i = 0; $i < $n;) {
            $hit = false;
            foreach ($rules as [$from, $to]) {
                if ($from instanceof __IntlUSet) {
                    $c = mb_substr(substr($s, $i, 4), 0, 1, 'UTF-8');
                    if ($c !== '' && $from->has(mb_ord($c, 'UTF-8'))) {
                        $o .= $to instanceof __IntlUSet ? $c : $to;
                        $i += strlen($c);
                        $hit = true;
                        break;
                    }
                } elseif ($from !== '' && substr_compare($s, $from, $i, strlen($from)) === 0) {
                    $o .= $to instanceof __IntlUSet ? $from : $to;
                    $i += strlen($from);
                    $hit = true;
                    break;
                }
            }
            if (!$hit) {
                $c = mb_substr(substr($s, $i, 4), 0, 1, 'UTF-8');
                $c = $c === '' ? $s[$i] : $c;
                $o .= $c;
                $i += strlen($c);
            }
        }
        return $o;
    }
}

class Transliterator
{
    public const FORWARD = 0;
    public const REVERSE = 1;

    public readonly string $id;
    private array $steps = [];
    private ?__IntlUSet $filter = null;
    private ?string $rules = null;
    private int $direction = 0;
    private int $errCode = 0;
    private string $errMsg = 'U_ZERO_ERROR';

    final private function __construct()
    {
    }

    private static function make(string $id, array $steps, ?__IntlUSet $filter, int $direction): Transliterator
    {
        $t = new Transliterator();
        $t->id = $id;
        $t->steps = $steps;
        $t->filter = $filter;
        $t->direction = $direction;
        return $t;
    }

    public static function create(string $id, int $direction = self::FORWARD): ?Transliterator
    {
        return self::open($id, $direction, 'transliterator_create');
    }

    /** @internal */
    public static function open(string $id, int $direction, string $fn): ?Transliterator
    {
        __Intl::ok();
        if ($direction !== self::FORWARD && $direction !== self::REVERSE) {
            throw new ValueError("$fn(): Argument #2 (\$direction) must be either Transliterator::FORWARD or Transliterator::REVERSE");
        }
        $p = __IntlTr::parse($id, $direction === self::REVERSE);
        if ($p === null) {
            __Intl::error(65569, "transliterator_create: unable to open ICU transliterator with id \"$id\"");
            return null;
        }
        return self::make($p[0], $p[1], $p[2], $direction);
    }

    public static function createFromRules(string $rules, int $direction = self::FORWARD): ?Transliterator
    {
        __Intl::ok();
        [$steps, $err] = __IntlTrRules::compile($rules, $direction === self::REVERSE);
        if ($err >= 0) {
            $pre = substr($rules, max(0, $err - 15), min(15, $err));
            $post = substr($rules, $err, 15);
            __Intl::error(65555, "transliterator_create_from_rules: unable to create ICU transliterator from rules (parse error at offset $err, after \"$pre\", before or at \"$post\")");
            return null;
        }
        $t = self::make('RulesTransPHP', $steps, null, $direction);
        $t->rules = $rules;
        return $t;
    }

    public function createInverse(): ?Transliterator
    {
        __Intl::ok();
        if ($this->rules !== null) {
            return self::createFromRules($this->rules, 1 - $this->direction);
        }
        $p = __IntlTr::parse($this->id, true);
        if ($p === null) {
            __Intl::error(65569, 'transliterator_create_inverse: could not create inverse ICU transliterator');
            return null;
        }
        return self::make($p[0], $p[1], $p[2], 1 - $this->direction);
    }

    public static function listIDs(): array|false
    {
        return __IntlTr::ids();
    }

    public function transliterate(string $string, int $start = 0, int $end = -1): string|false
    {
        return $this->run($string, $start, $end, 'Transliterator::transliterate');
    }

    /** @internal */
    public function run(string $string, int $start, int $end, string $fn): string|false
    {
        $this->errCode = 0;
        $this->errMsg = 'U_ZERO_ERROR';
        __Intl::ok();
        if ($start < 0) {
            throw new ValueError("$fn(): Argument #2 (\$start) must be greater than or equal to 0");
        }
        if ($end !== -1 && $start > $end) {
            throw new ValueError("$fn(): Argument #2 (\$start) must be less than or equal to argument #3 (\$end)");
        }
        if (!mb_check_encoding($string, 'UTF-8')) {
            $this->errCode = 10;
            $this->errMsg = 'String conversion of string to UTF-16 failed: U_INVALID_CHAR_FOUND';
            __Intl::error(10, 'String conversion of string to UTF-16 failed');
            return false;
        }
        // UTF-16 offsets
        $cps = preg_split('//u', $string, -1, PREG_SPLIT_NO_EMPTY);
        $units = 0;
        $at = [];
        foreach ($cps as $k => $c) {
            $at[$units] = $k;
            $units += strlen($c) === 4 ? 2 : 1;
        }
        $at[$units] = count($cps);
        if ($start > $units || $end > $units) {
            $this->errCode = 1;
            $this->errMsg = "transliterator_transliterate: Neither \"start\" nor the \"end\" arguments can exceed the number of UTF-16 code units (in this case, $units): U_ILLEGAL_ARGUMENT_ERROR";
            __Intl::error(1, "transliterator_transliterate: Neither \"start\" nor the \"end\" arguments can exceed the number of UTF-16 code units (in this case, $units)");
            return false;
        }
        if ($start === 0 && ($end === -1 || $end === $units)) {
            return $this->apply($string);
        }
        $a = $at[$start] ?? 0;
        $b = $end === -1 ? count($cps) : ($at[$end] ?? count($cps));
        return implode('', array_slice($cps, 0, $a)) . $this->apply(implode('', array_slice($cps, $a, $b - $a))) . implode('', array_slice($cps, $b));
    }

    private function apply(string $s): string
    {
        if ($this->filter !== null) {
            $f = $this->filter;
            $o = '';
            $run = '';
            $in = null;
            foreach (preg_split('//u', $s, -1, PREG_SPLIT_NO_EMPTY) as $c) {
                $m = $f->has(mb_ord($c, 'UTF-8'));
                if ($in !== null && $m !== $in) {
                    $o .= $in ? $this->steps($run) : $run;
                    $run = '';
                }
                $in = $m;
                $run .= $c;
            }
            return $o . ($run === '' ? '' : ($in ? $this->steps($run) : $run));
        }
        return $this->steps($s);
    }

    private function steps(string $s): string
    {
        foreach ($this->steps as [$kind, $filter]) {
            $s = __IntlTr::step($kind, $s, $filter);
        }
        return $s;
    }

    public function getErrorCode(): int|false
    {
        return $this->errCode;
    }

    public function getErrorMessage(): string|false
    {
        return $this->errMsg;
    }
}

function transliterator_create(string $id, int $direction = Transliterator::FORWARD): ?Transliterator
{
    return Transliterator::open($id, $direction, 'transliterator_create');
}

function transliterator_create_from_rules(string $rules, int $direction = Transliterator::FORWARD): ?Transliterator
{
    return Transliterator::createFromRules($rules, $direction);
}

function transliterator_list_ids(): array|false
{
    return Transliterator::listIDs();
}

function transliterator_create_inverse(Transliterator $transliterator): ?Transliterator
{
    return $transliterator->createInverse();
}

function transliterator_transliterate(Transliterator|string $transliterator, string $string, int $start = 0, int $end = -1): string|false
{
    if (is_string($transliterator)) {
        $t = Transliterator::open($transliterator, Transliterator::FORWARD, 'transliterator_transliterate');
        if ($t === null) {
            $msg = intl_get_error_message();
            trigger_error("transliterator_transliterate(): Could not create transliterator with ID \"$transliterator\" ($msg)", E_USER_WARNING);
            return false;
        }
        return $t->run($string, $start, $end, 'transliterator_transliterate');
    }
    return $transliterator->run($string, $start, $end, 'transliterator_transliterate');
}

function transliterator_get_error_code(Transliterator $transliterator): int|false
{
    return $transliterator->getErrorCode();
}

function transliterator_get_error_message(Transliterator $transliterator): string|false
{
    return $transliterator->getErrorMessage();
}
