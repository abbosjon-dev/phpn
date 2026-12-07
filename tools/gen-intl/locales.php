<?php
// tools/gen-intl.php: per-locale CLDR data (runtime/intl/loc_<id>.h, locales.json) and global data (global.h)

declare(strict_types=1);

function genLocales(string $out, array $locales, string $stamp): void
{
    $data = [];
    foreach ($locales as $loc) {
        fwrite(STDERR, "locale $loc\n");
        $data[$loc] = localeData($loc);
    }
    $index = [];
    foreach ($locales as $loc) {
        $base = baseLocale($loc, $locales);
        $d = $base === null ? $data[$loc] : diffData($data[$base], $data[$loc]);
        if ($base !== null) {
            $d['_b'] = $base;
        }
        $json = json_encode($d, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $var = 'phpn_intl_loc_' . strtolower($loc);
        file_put_contents("$out/loc_$loc.h", "$stamp\n/* locale $loc" . ($base !== null ? " (stored as the difference from $base)" : '')
            . " — linked when listed in phpn.json \"intl\": {\"locales\": [...]} (docs/language/intl.md) */\n"
            . "static const char {$var}[] =\n    " . cString($json) . ";\n");
        $index[$loc] = ['base' => $base, 'bytes' => strlen($json)];
    }
    ksort($index);
    file_put_contents("$out/locales.json", json_encode(['icu' => INTL_ICU_VERSION, 'default' => DEFAULT_LOCALES, 'locales' => $index],
        JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
    genGlobal($out, $stamp);
}

/** the locale a locale's data is stored as a difference from: en_GB -> en, uz_Cyrl -> uz, en -> none */
function baseLocale(string $loc, array $all): ?string
{
    $parts = explode('_', $loc);
    while (count($parts) > 1) {
        array_pop($parts);
        $p = implode('_', $parts);
        if (in_array($p, $all, true)) {
            return $p;
        }
    }
    return null;
}

/** $b with only what differs from $a (lists are compared whole; a key missing in $b becomes null) */
function diffData(array $a, array $b): array
{
    $out = [];
    foreach ($b as $k => $v) {
        if (!array_key_exists($k, $a)) {
            $out[$k] = $v;
        } elseif (is_array($v) && is_array($a[$k]) && !array_is_list($v) && !array_is_list($a[$k])) {
            $d = diffData($a[$k], $v);
            if ($d) {
                $out[$k] = $d;
            }
        } elseif ($v !== $a[$k]) {
            $out[$k] = $v;
        }
    }
    foreach ($a as $k => $v) {
        if (!array_key_exists($k, $b)) {
            $out[$k] = null;
        }
    }
    return $out;
}

function localeData(string $loc): array
{
    $L = $loc;
    $d = ['num' => numberData($L), 'date' => dateData($L), 'names' => nameData($L)];
    return $d;
}

function numberData(string $L): array
{
    $f = new NumberFormatter($L, NumberFormatter::DECIMAL);
    $sym = [];
    for ($i = 0; $i <= 28; $i++) {
        $sym[] = (string)$f->getSymbol($i);
    }
    $pat = [];
    foreach (['dec' => NumberFormatter::DECIMAL, 'pct' => NumberFormatter::PERCENT, 'cur' => NumberFormatter::CURRENCY,
        'acc' => NumberFormatter::CURRENCY_ACCOUNTING, 'sci' => NumberFormatter::SCIENTIFIC] as $k => $style) {
        $pat[$k] = (new NumberFormatter($L, $style))->getPattern();
    }
    // minimum grouping digits: es, pl ... do not group 4-digit numbers
    $gf = new NumberFormatter($L, NumberFormatter::DECIMAL);
    $gf->setPattern("#,##0");
    $g = $gf->format(1000);
    $mg = str_contains($g, $sym[1]) ? 1 : 2;
    $cur = [];
    foreach (CURRENCIES as $c) {
        $s = (new NumberFormatter("$L@currency=$c", NumberFormatter::CURRENCY))->getSymbol(NumberFormatter::CURRENCY_SYMBOL);
        if ($s !== $c) {
            $cur[$c] = $s;
        }
    }
    $sp = new NumberFormatter($L, NumberFormatter::SPELLOUT);
    $spRules = pruneRbnf($sp->getPattern(), $sp->getTextAttribute(NumberFormatter::DEFAULT_RULESET), (string)$sp->getTextAttribute(NumberFormatter::PUBLIC_RULESETS));
    $or = new NumberFormatter($L, NumberFormatter::ORDINAL);
    $du = new NumberFormatter($L, NumberFormatter::DURATION);
    return [
        'sym' => $sym, 'pat' => $pat, 'mg' => $mg, 'cur' => $cur,
        'rbnf' => [
            'spell' => [$sp->getTextAttribute(NumberFormatter::DEFAULT_RULESET), $spRules],
            'ord' => [$or->getTextAttribute(NumberFormatter::DEFAULT_RULESET), $or->getPattern()],
            'dur' => [$du->getTextAttribute(NumberFormatter::DEFAULT_RULESET), $du->getPattern()],
        ],
    ];
}

/** the spellout rule sets an app can reach (default, numbering, cardinal, ordinal and the private sets they use) */
function pruneRbnf(string $text, string $default, string $public): string
{
    $sets = [];
    $cur = null;
    foreach (explode("\n", $text) as $line) {
        if ($line === '') {
            continue;
        }
        if (preg_match('/^(%%?[\w-]+):$/u', $line, $m)) {
            $cur = $m[1];
            $sets[$cur] = [];
            continue;
        }
        $sets[$cur][] = $line;
    }
    $want = [$default];
    foreach (explode(';', rtrim($public, ';')) as $p) {
        if (preg_match('/^%spellout-(numbering(-year)?|cardinal(-masculine|-feminine)?|ordinal(-masculine)?)$/', $p)) {
            $want[] = $p;
        }
    }
    $keep = [];
    $todo = $want;
    while ($todo) {
        $n = array_pop($todo);
        if (isset($keep[$n]) || !isset($sets[$n])) {
            continue;
        }
        $keep[$n] = true;
        preg_match_all('/%%?[\w-]+/u', implode("\n", $sets[$n]), $m);
        foreach ($m[0] as $r) {
            $todo[] = $r;
        }
    }
    $o = '';
    foreach ($sets as $n => $rules) {
        if (isset($keep[$n])) {
            $o .= "$n:\n" . implode("\n", $rules) . "\n";
        }
    }
    return $o;
}

function fmtUtc(string $L, string $pattern, int $ts, string $tz = 'UTC'): string
{
    $d = new IntlDateFormatter($L, IntlDateFormatter::NONE, IntlDateFormatter::NONE, $tz, IntlDateFormatter::GREGORIAN, $pattern);
    return (string)$d->format($ts);
}

function dateData(string $L): array
{
    $styles = [IntlDateFormatter::FULL, IntlDateFormatter::LONG, IntlDateFormatter::MEDIUM, IntlDateFormatter::SHORT];
    $dp = $tp = $glue = $rglue = [];
    foreach ($styles as $s) {
        $dp[] = (new IntlDateFormatter($L, $s, IntlDateFormatter::NONE, 'UTC'))->getPattern();
        $tp[] = (new IntlDateFormatter($L, IntlDateFormatter::NONE, $s, 'UTC'))->getPattern();
    }
    foreach ($styles as $i => $s) {
        $both = (new IntlDateFormatter($L, $s, $s, 'UTC'))->getPattern();
        $glue[] = gluePattern($both, $dp[$i], $tp[$i]);
    }
    // relative styles: "today", "yesterday" ... (RELATIVE_FULL ... RELATIVE_SHORT)
    $rel = [];
    $base = 1700000000 - 1700000000 % 86400 + 43200;
    foreach ([-2, -1, 0, 1, 2] as $off) {
        $plain = (new IntlDateFormatter($L, IntlDateFormatter::SHORT, IntlDateFormatter::NONE, 'UTC'))->format(time() + $off * 86400);
        $r = (new IntlDateFormatter($L, IntlDateFormatter::RELATIVE_SHORT, IntlDateFormatter::NONE, 'UTC'))->format(time() + $off * 86400);
        if ($r !== $plain) {
            $rel[(string)$off] = $r;
        }
    }
    $relLong = [];
    foreach ([-2, -1, 0, 1, 2] as $off) {
        $plain = (new IntlDateFormatter($L, IntlDateFormatter::FULL, IntlDateFormatter::NONE, 'UTC'))->format(time() + $off * 86400);
        $r = (new IntlDateFormatter($L, IntlDateFormatter::RELATIVE_FULL, IntlDateFormatter::NONE, 'UTC'))->format(time() + $off * 86400);
        if ($r !== $plain && isset($rel[(string)$off]) && $r !== $rel[(string)$off]) {
            $relLong[(string)$off] = $r;
        }
    }
    foreach ($styles as $i => $s) {
        $both = (new IntlDateFormatter($L, $s + 128, $s, 'UTC'));
        $today = $both->format(time());
        $time = (new IntlDateFormatter($L, IntlDateFormatter::NONE, $s, 'UTC'))->format(time());
        $word = $rel['0'] ?? null;
        $rglue[] = $word !== null && str_contains($today, $word) && str_contains($today, $time)
            ? str_replace([$word, $time], ['{1}', '{0}'], $today) : $glue[$i];
    }
    $names = [];
    $months = [];
    foreach (['MMMM', 'MMM', 'MMMMM', 'LLLL', 'LLL', 'LLLLL'] as $p) {
        $row = [];
        for ($m = 1; $m <= 12; $m++) {
            $row[] = fmtUtc($L, $p, gmmktime(12, 0, 0, $m, 15, 2023));
        }
        $months[$p] = $row;
    }
    $days = [];
    foreach (['EEEE', 'EEE', 'EEEEEE', 'EEEEE', 'cccc', 'ccc', 'cccccc', 'ccccc'] as $p) {
        $row = [];
        for ($w = 0; $w < 7; $w++) {
            $row[] = fmtUtc($L, $p, gmmktime(12, 0, 0, 1, 1 + $w, 2023)); // 2023-01-01: Sunday
        }
        $days[$p] = $row;
    }
    $ampm = [];
    foreach (['a', 'aaaa', 'aaaaa'] as $p) {
        $ampm[$p] = [fmtUtc($L, $p, gmmktime(3, 0, 0, 1, 1, 2023)), fmtUtc($L, $p, gmmktime(15, 0, 0, 1, 1, 2023))];
    }
    $eras = [];
    foreach (['G', 'GGGG', 'GGGGG'] as $p) {
        $eras[$p] = [fmtUtc($L, $p, -70000000000), fmtUtc($L, $p, 0)];
    }
    $q = [];
    foreach (['QQQ', 'QQQQ', 'qqq', 'qqqq'] as $p) {
        $row = [];
        for ($i = 0; $i < 4; $i++) {
            $row[] = fmtUtc($L, $p, gmmktime(12, 0, 0, 1 + 3 * $i, 15, 2023));
        }
        $q[$p] = $row;
    }
    $cal = IntlCalendar::createInstance('UTC', $L);
    // localized digits in dates (ar: Arabic-Indic)
    $zero = fmtUtc($L, 'd', gmmktime(12, 0, 0, 1, 10, 2023));
    $zero = mb_substr($zero, 1, 1);
    return [
        'dp' => $dp, 'tp' => $tp, 'glue' => $glue, 'rglue' => $rglue, 'rel' => $rel ?: null, 'relf' => $relLong ?: null,
        'none' => (new IntlDateFormatter($L, IntlDateFormatter::NONE, IntlDateFormatter::NONE, 'UTC'))->getPattern(),
        'M' => $months, 'E' => $days, 'a' => $ampm, 'G' => $eras, 'Q' => $q,
        'fd' => $cal->getFirstDayOfWeek(), 'md' => $cal->getMinimalDaysInFirstWeek(), 'zero' => $zero,
        'tz' => zoneData($L),
    ];
}

function gluePattern(string $both, string $date, string $time): string
{
    $i = strpos($both, $date);
    $j = strpos($both, $time);
    if ($i === false || $j === false) {
        return '{1} {0}';
    }
    if ($i < $j) {
        return substr($both, 0, $i) . '{1}' . substr($both, $i + strlen($date), $j - $i - strlen($date)) . '{0}' . substr($both, $j + strlen($time));
    }
    return substr($both, 0, $j) . '{0}' . substr($both, $j + strlen($time), $i - $j - strlen($time)) . '{1}' . substr($both, $i + strlen($date));
}

function zoneData(string $L): array
{
    $zero = fmtUtc($L, 'OOOO', 0, 'UTC');
    $plus = fmtUtc($L, 'OOOO', 0, 'Asia/Tashkent');
    $minus = fmtUtc($L, 'OOOO', 0, 'Etc/GMT+8');
    $re = '/^(.*?)([^\p{Nd}]*)(\p{Nd}+)(\p{P}?)(\p{Nd}+)(.*)$/u';
    preg_match($re, $plus, $p);
    preg_match($re, $minus, $m);
    // [GMT zero, prefix, suffix, plus sign, minus sign, separator]
    $gmt = [$zero, $p[1], $p[6], $p[2], $m[2], $p[4]];
    // names: distinct [long standard, long daylight, short standard, short daylight, long generic] tuples; z: for each
    // zone of ZONES (global.h) the index of its tuple, -1 for the GMT format
    $tuples = [];
    $index = [];
    $jan = gmmktime(12, 0, 0, 1, 15, 2023);
    $jul = gmmktime(12, 0, 0, 7, 15, 2023);
    foreach (zoneList() as $z) {
        $tz = new DateTimeZone($z);
        $janDst = (new DateTime("@$jan"))->setTimezone($tz)->format('I') === '1';
        $julDst = (new DateTime("@$jul"))->setTimezone($tz)->format('I') === '1';
        $std = $janDst ? $jul : $jan;
        $dst = $janDst ? $jan : ($julDst ? $jul : null);
        $row = [
            fmtUtc($L, 'zzzz', $std, $z), $dst !== null ? fmtUtc($L, 'zzzz', $dst, $z) : null,
            fmtUtc($L, 'z', $std, $z), $dst !== null ? fmtUtc($L, 'z', $dst, $z) : null,
            fmtUtc($L, 'vvvv', $std, $z), fmtUtc($L, 'v', $std, $z),
        ];
        // GMT-format values are computed at run time
        foreach ($row as $i => $v) {
            $t = $i === 1 || $i === 3 ? (int)$dst : $std;
            if ($v === null) {
                continue;
            }
            if ($v !== null && ($v === fmtUtc($L, 'OOOO', $t, $z) || $v === fmtUtc($L, 'O', $t, $z))) {
                $row[$i] = null;
            }
        }
        // '=': the same as the long generic name (short generic) / the long standard name (long generic)
        if ($row[5] !== null && $row[5] === $row[4]) {
            $row[5] = '=';
        }
        if ($row[4] !== null && $row[4] === $row[0]) {
            $row[4] = '=';
        }
        while ($row && end($row) === null) {
            array_pop($row);
        }
        if (!$row) {
            $index[] = -1;
            continue;
        }
        $key = json_encode($row, JSON_UNESCAPED_UNICODE);
        if (!isset($tuples[$key])) {
            $tuples[$key] = count($tuples);
        }
        $index[] = $tuples[$key];
    }
    return ['gmt' => $gmt, 'n' => array_map(fn ($k) => json_decode($k, true), array_keys($tuples)), 'z' => $index];
}

/** ZONES that PHP knows, canonical ones only (aliases: global.h) */
function zoneList(): array
{
    static $list = null;
    if ($list !== null) {
        return $list;
    }
    $list = [];
    foreach (ZONES as $z) {
        $canon = IntlTimeZone::getCanonicalID($z) ?: $z;
        if ($canon !== $z && in_array($canon, ZONES, true) && zoneKnown($canon)) {
            continue;
        }
        if (zoneKnown($z)) {
            $list[] = $z;
        }
    }
    return $list;
}

/** whether PHP (DateTimeZone) knows a zone id: system tzdata may lack backward links such as Asia/Calcutta */
function zoneKnown(string $z): bool
{
    try {
        new DateTimeZone($z);
        return true;
    } catch (Exception) {
        return false;
    }
}

function nameData(string $L): array
{
    static $codes = null;
    if ($codes === null) {
        $langs = [];
        foreach (ResourceBundle::create('en', 'ICUDATA-lang')['Languages'] as $k => $v) {
            if (strlen($k) === 2 || in_array($k, ['fil', 'haw', 'yue', 'ast', 'ckb', 'kok', 'mai', 'sah', 'tlh', 'chr', 'kab', 'nds', 'gsw', 'zgh'], true)) {
                $langs[] = $k;
            }
        }
        $regions = [];
        foreach (ResourceBundle::create('en', 'ICUDATA-region')['Countries'] as $k => $v) {
            if (strlen($k) === 2 || in_array($k, ['001', '150', '419'], true)) {
                $regions[] = $k;
            }
        }
        $scripts = ['Arab', 'Armn', 'Beng', 'Cyrl', 'Deva', 'Ethi', 'Geor', 'Grek', 'Gujr', 'Guru', 'Hang', 'Hani', 'Hans',
            'Hant', 'Hebr', 'Hira', 'Jpan', 'Kana', 'Khmr', 'Knda', 'Kore', 'Laoo', 'Latn', 'Mlym', 'Mong', 'Mymr', 'Orya',
            'Sinh', 'Taml', 'Telu', 'Thaa', 'Thai', 'Tibt', 'Zyyy', 'Zzzz'];
        $codes = [$langs, $regions, $scripts];
    }
    [$langs, $regions, $scripts] = $codes;
    $lang = $region = $script = [];
    foreach ($langs as $c) {
        $n = Locale::getDisplayLanguage($c, $L);
        if ($n !== $c) {
            $lang[$c] = $n;
        }
    }
    foreach ($regions as $c) {
        $n = Locale::getDisplayRegion("und_$c", $L);
        if ($n !== $c) {
            $region[$c] = $n;
        }
    }
    foreach ($scripts as $c) {
        $n = Locale::getDisplayScript("und_$c", $L);
        if ($n !== $c) {
            $script[$c] = $n;
        }
    }
    // the pattern "{0} ({1})" and the separator "{0}, {1}" (from a name with a language, a script and a region)
    $l = Locale::getDisplayLanguage('en', $L);
    $s = Locale::getDisplayScript('und_Latn', $L);
    $r = Locale::getDisplayRegion('und_US', $L);
    $full = Locale::getDisplayName('en_Latn_US', $L);
    $pattern = '{0} ({1})';
    $sep = '{0}, {1}';
    $a = strpos($full, $l);
    $b = strpos($full, $s);
    $c = strpos($full, $r);
    if ($a === 0 && $b !== false && $c !== false && $b < $c) {
        $pattern = '{0}' . substr($full, strlen($l), $b - strlen($l)) . '{1}' . substr($full, $c + strlen($r));
        $sep = '{0}' . substr($full, $b + strlen($s), $c - $b - strlen($s)) . '{1}';
    }
    // names whose display in a locale name differs from the stand-alone one (zh_Hans: "Chinese (Simplified)")
    $ctx = [];
    foreach (['zh_Hans', 'zh_Hant', 'sr_Latn', 'sr_Cyrl', 'uz_Cyrl', 'uz_Latn', 'uz_Arab', 'az_Cyrl'] as $id) {
        $plain = Locale::getDisplayLanguage($id, $L);
        $sn = Locale::getDisplayScript($id, $L);
        $got = Locale::getDisplayName($id, $L);
        $expect = str_replace(['{0}', '{1}'], [$plain, $sn], $pattern);
        if ($got !== $expect && str_starts_with($got, $plain)) {
            $inner = substr($got, strlen($plain));
            $pre = strstr($pattern, '{1}', true);
            $pre = substr($pre, 3);
            $post = substr($pattern, strpos($pattern, '{1}') + 3);
            if (str_starts_with($inner, $pre) && str_ends_with($inner, $post)) {
                $ctx[substr($id, 3)] = substr($inner, strlen($pre), strlen($inner) - strlen($pre) - strlen($post));
            }
        }
    }
    return ['lang' => $lang, 'region' => $region, 'script' => $script, 'pat' => $pattern, 'sep' => $sep, 'sctx' => $ctx ?: null];
}

function genGlobal(string $out, string $stamp): void
{
    $digits = [];
    foreach (CURRENCIES as $c) {
        $f = new NumberFormatter("en@currency=$c", NumberFormatter::CURRENCY);
        $n = $f->getAttribute(NumberFormatter::MAX_FRACTION_DIGITS);
        if ($n !== 2) {
            $digits[$c] = $n;
        }
    }
    $regionCur = [];
    foreach (ResourceBundle::create('en', 'ICUDATA-region')['Countries'] as $r => $_) {
        if (strlen($r) !== 2) {
            continue;
        }
        $c = (new NumberFormatter("en_$r", NumberFormatter::CURRENCY))->getSymbol(NumberFormatter::INTL_CURRENCY_SYMBOL);
        if ($c !== 'XXX' && $c !== '') {
            $regionCur[$r] = $c;
        }
    }
    $aliases = [];
    foreach (ZONES as $z) {
        $canon = IntlTimeZone::getCanonicalID($z) ?: $z;
        if ($canon !== $z && in_array($canon, ZONES, true) && zoneKnown($canon)) {
            $aliases[$z] = $canon;
        }
    }
    // first day of the week / minimal days per region (week numbers, 'e' and 'c')
    $weeks = [];
    foreach (ResourceBundle::create('en', 'ICUDATA-region')['Countries'] as $r => $_) {
        if (strlen($r) !== 2) {
            continue;
        }
        $cal = IntlCalendar::createInstance('UTC', "en_$r");
        $w = $cal->getFirstDayOfWeek() * 10 + $cal->getMinimalDaysInFirstWeek();
        if ($w !== 11) {
            $weeks[$r] = $w;
        }
    }
    $json = json_encode(['curdig' => $digits, 'regcur' => $regionCur, 'zones' => zoneList(), 'zalias' => $aliases, 'week' => $weeks],
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    file_put_contents("$out/global.h", "$stamp\n/* locale-independent data: currency fraction digits, region currencies, zone aliases, week rules */\n"
        . "static const char phpn_intl_global[] =\n    " . cString($json) . ";\n");
}
