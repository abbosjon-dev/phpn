<?php
// phpn: PHP's intl extension without ICU (docs/language/intl.md) — locale data, plural rules, NumberFormatter (decimal,
// currency, percent, scientific, spellout/ordinal/duration through a rule-based number format engine) and Locale.
// The CLDR data comes from runtime/intl/loc_<id>.h (tools/gen-intl.php); dates: lib/intl_date.php, messages:
// lib/intl_msg.php.

/** the linked locale data (runtime/mod_intl.c) */
final class __IntlData
{
    private static array $cache = [];
    private static ?array $glob = null;
    private static ?array $ids = null;
    /** scripts a language is written in by default (uz_Latn is uz) */
    private const SCRIPT = ['en' => 'Latn', 'uz' => 'Latn', 'ru' => 'Cyrl', 'de' => 'Latn', 'fr' => 'Latn', 'es' => 'Latn',
        'tr' => 'Latn', 'ar' => 'Arab', 'ja' => 'Jpan', 'zh' => 'Hans', 'sr' => 'Cyrl', 'kk' => 'Cyrl', 'az' => 'Latn',
        'uk' => 'Cyrl', 'be' => 'Cyrl', 'tg' => 'Cyrl', 'ky' => 'Cyrl', 'mn' => 'Cyrl', 'fa' => 'Arab', 'he' => 'Hebr',
        'ko' => 'Kore', 'hi' => 'Deva', 'el' => 'Grek', 'ka' => 'Geor', 'hy' => 'Armn', 'th' => 'Thai'];

    /** @return array<string, int> linked locale ids */
    public static function ids(): array
    {
        return self::$ids ??= array_flip(__intl_locs());
    }

    public static function global(): array
    {
        return self::$glob ??= json_decode(__intl_global(), true);
    }

    /** the linked locale that serves $locale (uz_Cyrl_UZ -> uz_Cyrl, de_AT -> de), null when its language is not linked */
    public static function find(string $locale): ?string
    {
        $p = __Intl::parse($locale);
        $l = __Intl::LANG_ALIAS[$p['language']] ?? $p['language'];
        if ($l === '') {
            return null;
        }
        $s = $p['script'];
        if ($s === (self::SCRIPT[$l] ?? '')) {
            $s = '';
        }
        $r = $p['region'];
        if ($l === 'zh' && $s === '' && in_array($r, ['TW', 'HK', 'MO'], true)) {
            $s = 'Hant';
        }
        $ids = self::ids();
        $cands = [];
        if ($p['variants']) {
            $cands[] = $l . ($s !== '' ? "_$s" : '') . "_{$r}_" . implode('_', $p['variants']);
        }
        if ($s !== '' && $r !== '') {
            $cands[] = "{$l}_{$s}_$r";
        }
        if ($s !== '') {
            $cands[] = "{$l}_$s";
        }
        if ($r !== '') {
            $cands[] = "{$l}_$r";
        }
        $cands[] = $l;
        foreach ($cands as $c) {
            if (isset($ids[$c])) {
                return $c;
            }
        }
        return null;
    }

    /** the locale whose data is used for $locale: itself, else the default locale (as ICU falls back), else en */
    public static function resolve(string $locale): string
    {
        return self::find($locale) ?? self::find(__Intl::defaultLocale()) ?? (isset(self::ids()['en']) ? 'en' : (string)array_key_first(self::ids()));
    }

    /** the merged data of a linked locale */
    public static function get(string $id): array
    {
        if (isset(self::$cache[$id])) {
            return self::$cache[$id];
        }
        $json = __intl_loc($id);
        $d = $json === null ? [] : json_decode($json, true);
        if (isset($d['_b'])) {
            $d = self::merge(self::get($d['_b']), $d);
            unset($d['_b']);
        }
        return self::$cache[$id] = $d;
    }

    /** data of the locale serving $locale */
    public static function of(string $locale): array
    {
        return self::get(self::resolve($locale));
    }

    private static function merge(array $a, array $b): array
    {
        foreach ($b as $k => $v) {
            if ($v === null) {
                unset($a[$k]);
            } elseif (is_array($v) && isset($a[$k]) && is_array($a[$k]) && !array_is_list($v) && !array_is_list($a[$k])) {
                $a[$k] = self::merge($a[$k], $v);
            } else {
                $a[$k] = $v;
            }
        }
        return $a;
    }

    /** ICU's locale aliases: ids whose data lives under a script-qualified id */
    private const ALIAS = ['uz_UZ' => 'uz_Latn_UZ', 'uz_AF' => 'uz_Arab_AF', 'zh_CN' => 'zh_Hans_CN', 'zh_SG' => 'zh_Hans_SG',
        'zh_TW' => 'zh_Hant_TW', 'zh_HK' => 'zh_Hant_HK', 'zh_MO' => 'zh_Hant_MO', 'sr_RS' => 'sr_Cyrl_RS', 'sr_BA' => 'sr_Cyrl_BA',
        'sr_ME' => 'sr_Latn_ME', 'az_AZ' => 'az_Latn_AZ', 'bs_BA' => 'bs_Latn_BA', 'pa_IN' => 'pa_Guru_IN', 'pa_PK' => 'pa_Arab_PK',
        'ha_NG' => 'ha_Latn_NG', 'shi_MA' => 'shi_Tfng_MA', 'vai_LR' => 'vai_Vaii_LR', 'uz_Latn' => 'uz_Latn', 'kk_KZ' => 'kk_KZ'];

    /** the locale a formatter reports (getLocale): the requested id, ICU aliases resolved */
    public static function actual(string $locale): string
    {
        $id = __Intl::baseId($locale === '' ? __Intl::defaultLocale() : $locale);
        if (__Intl::parse($id)['language'] === '') {
            return __Intl::baseId(__Intl::defaultLocale());
        }
        return self::ALIAS[$id] ?? $id;
    }

    /** the locale a formatter's data comes from (ICU's actual locale): en_US -> en when en_US has no own $key data */
    public static function owner(string $locale, string $key): string
    {
        $id = self::find($locale);
        if ($id === null) {
            return self::actual(__Intl::defaultLocale());
        }
        while (true) {
            $json = __intl_loc($id);
            $d = $json === null ? [] : json_decode($json, true);
            if (!isset($d['_b']) || isset($d[$key])) {
                break;
            }
            $id = $d['_b'];
        }
        // the requested script / region stay when the data owner is the locale itself
        return $id === self::find($locale) ? self::actual($locale) : $id;
    }

    /** the language of a locale id (plural rules) */
    public static function lang(string $locale): string
    {
        $p = __Intl::parse($locale);
        return __Intl::LANG_ALIAS[$p['language']] ?? $p['language'];
    }
}

/** CLDR plural rules (cardinal and ordinal) */
final class __IntlPlural
{
    /** operands of a number given as its decimal string: [n, i, v, f, t] */
    public static function operands(string $s): array
    {
        $s = ltrim($s, '-');
        $dot = strpos($s, '.');
        $int = $dot === false ? $s : substr($s, 0, $dot);
        $frac = $dot === false ? '' : substr($s, $dot + 1);
        $i = (int)$int;
        $v = strlen($frac);
        $f = $v ? (int)$frac : 0;
        $tr = rtrim($frac, '0');
        $t = $tr === '' ? 0 : (int)$tr;
        return [(float)$s, $i, $v, $f, $t];
    }

    /** the decimal string a number is shown as by a default decimal format (max. 3 fraction digits) */
    public static function str(int|float $n): string
    {
        if (is_int($n)) {
            return (string)$n;
        }
        $d = __IntlDec::fromNumber($n);
        $d = __IntlDec::roundFrac($d, 3, 4);
        return __IntlDec::toPlain($d);
    }

    public static function cardinal(string $lang, int|float|string $num): string
    {
        [$n, $i, $v, $f, $t] = self::operands(is_string($num) ? $num : self::str($num));
        switch ($lang) {
            case 'ja': case 'zh': case 'ko': case 'vi': case 'th': case 'id': case 'ms': case 'km': case 'lo': case 'my': case 'yue':
                return 'other';
            case 'en': case 'de': case 'nl': case 'sv': case 'fi': case 'et': case 'it': case 'ca': case 'gl': case 'ur': case 'sw':
                if ($lang === 'it' || $lang === 'ca') {
                    if ($i !== 0 && $i % 1000000 === 0 && $v === 0) {
                        return 'many';
                    }
                }
                return $i === 1 && $v === 0 ? 'one' : 'other';
            case 'es':
                if ($n == 1) {
                    return 'one';
                }
                return $i !== 0 && $i % 1000000 === 0 && $v === 0 ? 'many' : 'other';
            case 'fr': case 'pt':
                if ($i === 0 || $i === 1) {
                    return 'one';
                }
                return $i !== 0 && $i % 1000000 === 0 && $v === 0 ? 'many' : 'other';
            case 'ru': case 'uk': case 'be':
                if ($v !== 0) {
                    return 'other';
                }
                if ($i % 10 === 1 && $i % 100 !== 11) {
                    return 'one';
                }
                if ($i % 10 >= 2 && $i % 10 <= 4 && ($i % 100 < 12 || $i % 100 > 14)) {
                    return 'few';
                }
                return 'many';
            case 'pl':
                if ($i === 1 && $v === 0) {
                    return 'one';
                }
                if ($v === 0 && $i % 10 >= 2 && $i % 10 <= 4 && ($i % 100 < 12 || $i % 100 > 14)) {
                    return 'few';
                }
                return $v === 0 ? 'many' : 'other';
            case 'cs': case 'sk':
                if ($i === 1 && $v === 0) {
                    return 'one';
                }
                if ($i >= 2 && $i <= 4 && $v === 0) {
                    return 'few';
                }
                return $v !== 0 ? 'many' : 'other';
            case 'ar':
                if ($n == 0) {
                    return 'zero';
                }
                if ($n == 1) {
                    return 'one';
                }
                if ($n == 2) {
                    return 'two';
                }
                if ($n == floor($n)) {
                    $m = (int)fmod($n, 100);
                    if ($m >= 3 && $m <= 10) {
                        return 'few';
                    }
                    if ($m >= 11 && $m <= 99) {
                        return 'many';
                    }
                }
                return 'other';
            case 'he':
                if (($i === 1 && $v === 0) || ($i === 0 && $v !== 0)) {
                    return 'one';
                }
                return $i === 2 && $v === 0 ? 'two' : 'other';
            case 'hi': case 'bn': case 'fa': case 'gu': case 'kn': case 'mr': case 'zu': case 'am':
                return $i === 0 || $n == 1 ? 'one' : 'other';
            default:
                // uz, tr, az, kk, ky, tk, ka, hu, el, bg, nb, da, ... : one: n = 1
                return $n == 1 ? 'one' : 'other';
        }
    }

    public static function ordinal(string $lang, int|float|string $num): string
    {
        [$n, $i] = self::operands(is_string($num) ? $num : self::str($num));
        $int = $n == floor($n);
        switch ($lang) {
            case 'en':
                if (!$int) {
                    return 'other';
                }
                if ($i % 10 === 1 && $i % 100 !== 11) {
                    return 'one';
                }
                if ($i % 10 === 2 && $i % 100 !== 12) {
                    return 'two';
                }
                return $i % 10 === 3 && $i % 100 !== 13 ? 'few' : 'other';
            case 'fr':
                return $n == 1 ? 'one' : 'other';
            case 'it':
                return $int && in_array($i, [11, 8, 80, 800], true) ? 'many' : 'other';
            case 'kk':
                return $int && ($i % 10 === 6 || $i % 10 === 9 || ($i % 10 === 0 && $n != 0)) ? 'many' : 'other';
            case 'az':
                return 'other';
            default:
                return 'other';
        }
    }
}

/**
 * Decimal numbers as [negative, digits, point]: the value is 0.<digits> * 10^point, digits without leading/trailing
 * zeros ("" for zero). Floats are taken from their shortest representation, as ICU does.
 */
final class __IntlDec
{
    public static function fromNumber(int|float|string $v): array
    {
        if (is_int($v)) {
            $s = (string)$v;
        } elseif (is_float($v)) {
            $s = var_export($v, true);
        } else {
            $s = trim($v);
        }
        $neg = false;
        if ($s !== '' && ($s[0] === '-' || $s[0] === '+')) {
            $neg = $s[0] === '-';
            $s = substr($s, 1);
        }
        $exp = 0;
        $e = strpos($s, 'E');
        if ($e === false) {
            $e = strpos($s, 'e');
        }
        if ($e !== false) {
            $exp = (int)substr($s, $e + 1);
            $s = substr($s, 0, $e);
        }
        $dot = strpos($s, '.');
        $int = $dot === false ? $s : substr($s, 0, $dot);
        $frac = $dot === false ? '' : substr($s, $dot + 1);
        $digits = $int . $frac;
        $point = strlen($int) + $exp;
        $lead = strlen($digits) - strlen(ltrim($digits, '0'));
        $digits = substr($digits, $lead);
        $point -= $lead;
        $digits = rtrim($digits, '0');
        if ($digits === '') {
            $point = 0;
        }
        return [$neg, $digits, $point];
    }

    public static function isZero(array $d): bool
    {
        return $d[1] === '';
    }

    /** multiplies by 10^$k */
    public static function shift(array $d, int $k): array
    {
        if ($d[1] !== '') {
            $d[2] += $k;
        }
        return $d;
    }

    /** multiplies by a positive integer */
    public static function mul(array $d, int $m): array
    {
        if ($m === 1 || $d[1] === '') {
            return $d;
        }
        // schoolbook multiplication on the digit string
        $a = $d[1];
        $res = '';
        $carry = 0;
        $len = strlen($a);
        $parts = [];
        for ($i = $len - 1; $i >= 0; $i--) {
            $p = (int)$a[$i] * $m + $carry;
            $parts[] = $p % 10;
            $carry = intdiv($p, 10);
        }
        $extra = 0;
        while ($carry > 0) {
            $parts[] = $carry % 10;
            $carry = intdiv($carry, 10);
            $extra++;
        }
        $res = implode('', array_reverse($parts));
        return self::fromParts($d[0], $res, $d[2] + $extra);
    }

    private static function fromParts(bool $neg, string $digits, int $point): array
    {
        $lead = strlen($digits) - strlen(ltrim($digits, '0'));
        $digits = rtrim(substr($digits, $lead), '0');
        return [$neg, $digits, $digits === '' ? 0 : $point - $lead];
    }

    /**
     * rounds to $keep digits counted from the left of the digit string (keep <= 0: everything after is dropped);
     * mode: NumberFormatter::ROUND_*
     */
    public static function roundAt(array $d, int $keep, int $mode): array
    {
        [$neg, $ds, $pt] = $d;
        $len = strlen($ds);
        if ($keep >= $len) {
            return $d;
        }
        if ($keep < 0) {
            // everything is below the rounding position: the first dropped digit is an implicit 0
            $kept = '';
            $first = 0;
            $rest = $ds !== '';
            $pt0 = $pt - $keep;
            $up = self::roundUp($mode, $neg, '', $first, $rest, true);
            if ($up) {
                return [$neg, '1', $pt0 + 1 - 0];
            }
            return [$neg, '', 0];
        }
        $kept = substr($ds, 0, $keep);
        $first = (int)$ds[$keep];
        $rest = rtrim(substr($ds, $keep + 1), '0') !== '';
        $up = self::roundUp($mode, $neg, $kept, $first, $rest, $keep === 0);
        if ($up) {
            // increment the kept digits
            $i = strlen($kept) - 1;
            $k = $kept;
            while ($i >= 0 && $k[$i] === '9') {
                $k[$i] = '0';
                $i--;
            }
            if ($i < 0) {
                $k = '1' . $k;
                $pt++;
            } else {
                $k[$i] = chr(ord($k[$i]) + 1);
            }
            return self::fromParts($neg, $k, $pt);
        }
        return self::fromParts($neg, $kept, $pt);
    }

    private static function roundUp(int $mode, bool $neg, string $kept, int $first, bool $rest, bool $noneKept): bool
    {
        $any = $first > 0 || $rest;
        if (!$any) {
            return false;
        }
        $last = $kept === '' ? 0 : (int)$kept[strlen($kept) - 1];
        return match ($mode) {
            0 => !$neg,                 // CEILING
            1 => $neg,                  // FLOOR
            2 => false,                 // DOWN
            3 => true,                  // UP
            5 => $first > 5 || ($first === 5 && $rest), // HALFDOWN
            6 => $first >= 5,           // HALFUP
            default => $first > 5 || ($first === 5 && ($rest || $last % 2 === 1)), // HALFEVEN
        };
    }

    /** rounds to $frac fraction digits */
    public static function roundFrac(array $d, int $frac, int $mode): array
    {
        if ($d[1] === '') {
            return $d;
        }
        return self::roundAt($d, $d[2] + $frac, $mode);
    }

    /** integer digits ("0" for none) and fraction digits of a decimal */
    public static function split(array $d): array
    {
        [, $ds, $pt] = $d;
        if ($ds === '') {
            return ['0', ''];
        }
        if ($pt <= 0) {
            return ['0', str_repeat('0', -$pt) . $ds];
        }
        if ($pt >= strlen($ds)) {
            return [$ds . str_repeat('0', $pt - strlen($ds)), ''];
        }
        return [substr($ds, 0, $pt), substr($ds, $pt)];
    }

    /** plain "123.45" form */
    public static function toPlain(array $d): string
    {
        [$i, $f] = self::split($d);
        return ($d[0] && $d[1] !== '' ? '-' : '') . $i . ($f !== '' ? '.' . $f : '');
    }

    public static function toFloat(array $d): float
    {
        return (float)self::toPlain($d);
    }
}

/** a parsed ICU decimal pattern with the formatter's settings (attributes) */
final class __IntlNum
{
    public string $posPrefix = '';
    public string $posSuffix = '';
    public ?string $negPrefix = null;
    public ?string $negSuffix = null;
    public int $minInt = 1;
    public int $maxInt = 2000000000;
    public int $minFrac = 0;
    public int $maxFrac = 3;
    public bool $useSig = false;
    public int $minSig = 1;
    public int $maxSig = 6;
    public int $g1 = 3;
    public int $g2 = 0;
    public bool $grouping = true;
    public int $multiplier = 1;
    public int $roundMode = 4;
    public float $roundInc = 0.0;
    public bool $decAlways = false;
    public int $expDigits = -1;
    public bool $expSign = false;
    public int $padWidth = 0;
    public string $padChar = ' ';
    public int $padPos = 0;
    public int $minGrouping = 1;
    public bool $currencyPattern = false;
    /** text attributes set explicitly (NumberFormatter::setTextAttribute) */
    public ?string $tPosPrefix = null;
    public ?string $tPosSuffix = null;
    public ?string $tNegPrefix = null;
    public ?string $tNegSuffix = null;

    public static function parse(string $pattern): ?self
    {
        $p = new self();
        $parts = self::splitSubpatterns($pattern);
        if ($parts === null) {
            return null;
        }
        [$pos, $neg] = $parts;
        $r = self::parseOne($pos);
        if ($r === null) {
            return null;
        }
        [$p->posPrefix, $num, $p->posSuffix] = $r;
        if ($neg !== null) {
            $rn = self::parseOne($neg);
            if ($rn !== null) {
                $p->negPrefix = $rn[0];
                $p->negSuffix = $rn[2];
            }
        }
        if (!$p->parseNumber($num)) {
            return null;
        }
        $aff = $p->posPrefix . $p->posSuffix;
        if (self::hasUnquoted($aff, '%')) {
            $p->multiplier = 100;
        } elseif (self::hasUnquoted($aff, "\u{2030}")) {
            $p->multiplier = 1000;
        }
        $p->currencyPattern = self::hasUnquoted($aff, "\u{00A4}");
        return $p;
    }

    /** [positive, negative|null] split at an unquoted ';' */
    private static function splitSubpatterns(string $s): ?array
    {
        $q = false;
        $n = strlen($s);
        for ($i = 0; $i < $n; $i++) {
            if ($s[$i] === "'") {
                $q = !$q;
            } elseif ($s[$i] === ';' && !$q) {
                return [substr($s, 0, $i), substr($s, $i + 1)];
            }
        }
        return [$s, null];
    }

    public static function hasUnquoted(string $s, string $c): bool
    {
        $q = false;
        $n = strlen($s);
        $cl = strlen($c);
        for ($i = 0; $i < $n; $i++) {
            if ($s[$i] === "'") {
                $q = !$q;
            } elseif (!$q && substr($s, $i, $cl) === $c) {
                return true;
            }
        }
        return false;
    }

    /** [prefix, number part, suffix] of one subpattern (prefix and suffix keep their quotes) */
    private static function parseOne(string $s): ?array
    {
        $n = strlen($s);
        $i = 0;
        $q = false;
        $start = -1;
        for (; $i < $n; $i++) {
            $c = $s[$i];
            if ($c === "'") {
                $q = !$q;
                continue;
            }
            if ($q) {
                continue;
            }
            if ($c === '*' && $i + 1 < $n) {
                $i++; // pad: handled below
                continue;
            }
            if (strpbrk($c, '#0123456789,.@') !== false) {
                $start = $i;
                break;
            }
        }
        if ($start < 0) {
            return [$s, '', ''];
        }
        $end = $start;
        while ($end < $n && strpbrk($s[$end], '#0123456789,.@E') !== false) {
            if ($s[$end] === 'E') {
                $end++;
                if ($end < $n && $s[$end] === '+') {
                    $end++;
                }
                while ($end < $n && $s[$end] === '0') {
                    $end++;
                }
                break;
            }
            $end++;
        }
        return [substr($s, 0, $start), substr($s, $start, $end - $start), substr($s, $end)];
    }

    /** the pattern of the current settings (as ICU's toPattern) */
    public function toPattern(): string
    {
        $int = '';
        if ($this->useSig) {
            $body = str_repeat('@', $this->minSig) . str_repeat('#', max(0, $this->maxSig - $this->minSig));
        } else {
            $width = max($this->minInt, $this->grouping && $this->g1 > 0 ? $this->g1 + ($this->g2 > 0 ? $this->g2 : 0) + 1 : 1);
            for ($i = 0; $i < $width; $i++) {
                $pos = $width - $i; // digits from the right, 1-based
                $int .= $pos <= $this->minInt ? '0' : '#';
                $rpos = $pos - 1;
                if ($this->grouping && $this->g1 > 0 && $rpos > 0 && ($rpos === $this->g1 || ($this->g2 > 0 && $rpos === $this->g1 + $this->g2))) {
                    $int .= ',';
                }
            }
            $frac = str_repeat('0', $this->minFrac) . str_repeat('#', max(0, $this->maxFrac - $this->minFrac));
            $body = $int . ($frac !== '' || $this->decAlways ? '.' . $frac : '');
        }
        if ($this->expDigits >= 0) {
            $body .= 'E' . ($this->expSign ? '+' : '') . str_repeat('0', max(1, $this->expDigits));
        }
        $s = $this->posPrefix . $body . $this->posSuffix;
        if ($this->negPrefix !== null) {
            $s .= ';' . $this->negPrefix . $body . ($this->negSuffix ?? '');
        }
        return $s;
    }

    private function parseNumber(string $num): bool
    {
        $exp = strpos($num, 'E');
        if ($exp !== false) {
            $e = substr($num, $exp + 1);
            $this->expSign = str_starts_with($e, '+');
            $this->expDigits = strlen(ltrim($e, '+'));
            $num = substr($num, 0, $exp);
        }
        $dot = strpos($num, '.');
        $int = $dot === false ? $num : substr($num, 0, $dot);
        $frac = $dot === false ? '' : substr($num, $dot + 1);
        $this->decAlways = $dot !== false && $frac === '' && $int !== '';
        // grouping sizes
        $commas = [];
        for ($i = 0; $i < strlen($int); $i++) {
            if ($int[$i] === ',') {
                $commas[] = $i;
            }
        }
        $digitsInt = str_replace(',', '', $int);
        if ($commas) {
            $last = end($commas);
            $this->g1 = strlen($int) - $last - 1;
            $this->grouping = $this->g1 > 0;
            if (count($commas) >= 2) {
                $prev = $commas[count($commas) - 2];
                $g2 = $last - $prev - 1;
                $this->g2 = $g2 !== $this->g1 ? $g2 : 0;
            }
        } else {
            $this->grouping = false;
            $this->g1 = 0;
        }
        if (str_contains($digitsInt . $frac, '@')) {
            $this->useSig = true;
            $all = $digitsInt . $frac;
            $this->minSig = substr_count($all, '@');
            $this->maxSig = $this->minSig + strlen(ltrim(substr($all, strrpos($all, '@') + 1), ',')) ;
            $this->maxSig = $this->minSig + substr_count(substr($all, strrpos($all, '@') + 1), '#');
            $this->minInt = 1;
            $this->minFrac = 0;
            $this->maxFrac = 0;
            return true;
        }
        $this->minInt = strlen($digitsInt) - strlen(ltrim($digitsInt, '#'));
        $this->minInt = strlen($digitsInt) - $this->minInt;
        $this->minFrac = strlen(rtrim($frac, '#'));
        $this->maxFrac = strlen($frac);
        // rounding increment: non-zero digits in the pattern
        if (preg_match('/[1-9]/', $digitsInt . $frac)) {
            $inc = ltrim(str_replace('#', '0', $digitsInt), '0') . ($frac !== '' ? '.' . str_replace('#', '0', $frac) : '');
            $this->roundInc = (float)$inc;
        }
        if ($this->expDigits >= 0) {
            $this->maxInt = strlen($digitsInt);
        }
        return true;
    }
}

/** number formatting with a pattern, the locale's symbols and a currency (used by NumberFormatter and others) */
final class __IntlFmt
{
    /** @param array $sym NumberFormatter symbols (index = *_SYMBOL constant; 18..26 digits one..nine) */
    public static function format(__IntlNum $p, array $sym, int|float $v, string $curSymbol, string $curCode, int $mg = 1): string
    {
        $neg = $v < 0 || (is_float($v) && $v == 0 && str_starts_with(var_export($v, true), '-'));
        if (is_float($v) && is_nan($v)) {
            return self::affix($p->posPrefix, $sym, $curSymbol, $curCode) . $sym[15] . self::affix($p->posSuffix, $sym, $curSymbol, $curCode);
        }
        if (is_float($v) && is_infinite($v)) {
            $body = $sym[14];
        } else {
            $d = __IntlDec::fromNumber($v);
            $d[0] = false;
            if ($p->multiplier === 100) {
                $d = __IntlDec::shift($d, 2);
            } elseif ($p->multiplier === 1000) {
                $d = __IntlDec::shift($d, 3);
            } elseif ($p->multiplier !== 1) {
                $d = __IntlDec::mul($d, abs($p->multiplier));
                if ($p->multiplier < 0) {
                    $neg = !$neg;
                }
            }
            $body = $p->expDigits >= 0 ? self::scientific($p, $sym, $d, $neg) : self::fixed($p, $sym, $d, $neg, $mg);
        }
        $currency = $p->currencyPattern;
        $dec = $currency ? $sym[10] : $sym[0];
        if ($neg) {
            if ($p->tNegPrefix !== null || $p->tNegSuffix !== null) {
                $pre = $p->tNegPrefix ?? '';
                $suf = $p->tNegSuffix ?? '';
            } elseif ($p->negPrefix !== null) {
                $pre = self::affix($p->negPrefix, $sym, $curSymbol, $curCode);
                $suf = self::affix($p->negSuffix ?? '', $sym, $curSymbol, $curCode);
            } else {
                $pre = $sym[6] . ($p->tPosPrefix ?? self::affix($p->posPrefix, $sym, $curSymbol, $curCode));
                $suf = $p->tPosSuffix ?? self::affix($p->posSuffix, $sym, $curSymbol, $curCode);
            }
        } else {
            $pre = $p->tPosPrefix ?? self::affix($p->posPrefix, $sym, $curSymbol, $curCode);
            $suf = $p->tPosSuffix ?? self::affix($p->posSuffix, $sym, $curSymbol, $curCode);
        }
        // currency spacing: a letter-like currency symbol next to a digit gets a no-break space
        if ($currency && $curSymbol !== '') {
            $rawPre = $neg && $p->negPrefix !== null ? $p->negPrefix : $p->posPrefix;
            $rawSuf = $neg && $p->negPrefix !== null ? ($p->negSuffix ?? '') : $p->posSuffix;
            if (str_ends_with(self::unquote($rawPre), "\u{00A4}") && $body !== '' && self::isDigitStart($body)
                && self::isLetterLike(mb_substr($pre, -1))) {
                $pre .= "\u{00A0}";
            }
            if (str_starts_with(self::unquote($rawSuf), "\u{00A4}") && $body !== '' && self::isDigitEnd($body)
                && self::isLetterLike(mb_substr($suf, 0, 1))) {
                $suf = "\u{00A0}" . $suf;
            }
        }
        $out = $pre . $body . $suf;
        if ($p->padWidth > 0) {
            $len = mb_strlen($out);
            if ($len < $p->padWidth) {
                $pad = str_repeat($p->padChar, $p->padWidth - $len);
                $out = match ($p->padPos) {
                    1 => $pre . $pad . $body . $suf,
                    2 => $pre . $body . $pad . $suf,
                    3 => $out . $pad,
                    default => $pad . $out,
                };
            }
        }
        return $out;
    }

    private static function unquote(string $s): string
    {
        return str_replace("'", '', $s);
    }

    private static function isLetterLike(string $c): bool
    {
        return $c !== '' && !preg_match('/^[\p{S}\p{Z}]$/u', $c);
    }

    private static function isDigitStart(string $s): bool
    {
        return preg_match('/^\p{Nd}/u', $s) === 1;
    }

    private static function isDigitEnd(string $s): bool
    {
        return preg_match('/\p{Nd}$/u', $s) === 1;
    }

    /** the digits of a non-negative decimal with grouping and separators */
    private static function fixed(__IntlNum $p, array $sym, array $d, bool $neg, int $mg): string
    {
        if ($p->useSig) {
            $d = __IntlDec::roundAt($d, $p->maxSig, $p->roundMode);
            [$int, $frac] = __IntlDec::split($d);
            $sig = strlen(ltrim($int . $frac, '0'));
            if ($int === '0') {
                $sig = strlen(ltrim($frac, '0'));
            }
            if ($d[1] === '') {
                $sig = 0;
            }
            if ($sig < $p->minSig) {
                // pad with zeros up to the minimum significant digits
                $need = $p->minSig - max($sig, $d[1] === '' ? 1 : $sig);
                if ($d[1] === '') {
                    $frac = str_repeat('0', max(0, $p->minSig - 1));
                } else {
                    $frac .= str_repeat('0', max(0, $p->minSig - $sig));
                }
            }
        } else {
            if ($p->roundInc > 0) {
                $f = __IntlDec::toFloat($d);
                $r = round($f / $p->roundInc) * $p->roundInc;
                $d = __IntlDec::fromNumber(round($r, $p->maxFrac));
                $d[0] = false;
            }
            $d = __IntlDec::roundFrac($d, $p->maxFrac, $p->roundMode);
            [$int, $frac] = __IntlDec::split($d);
            if (strlen($frac) < $p->minFrac) {
                $frac .= str_repeat('0', $p->minFrac - strlen($frac));
            }
        }
        if ($int === '0' && $p->minInt === 0 && !$p->useSig) {
            $int = $frac === '' ? '0' : '';
        }
        if (strlen($int) < $p->minInt) {
            $int = str_repeat('0', $p->minInt - strlen($int)) . $int;
        }
        if (strlen($int) > $p->maxInt) {
            $int = substr($int, -$p->maxInt);
        }
        $currency = $p->currencyPattern;
        $gsep = $currency ? $sym[17] : $sym[1];
        $dsep = $currency ? $sym[10] : $sym[0];
        $int = self::localDigits($int, $sym);
        $frac = self::localDigits($frac, $sym);
        if ($p->grouping && $p->g1 > 0) {
            $int = self::group($int, $p->g1, $p->g2, $gsep, max($mg, $p->minGrouping));
        }
        if ($frac !== '' || $p->decAlways) {
            return $int . $dsep . $frac;
        }
        return $int;
    }

    /** groups a (localized) digit string */
    public static function group(string $int, int $g1, int $g2, string $sep, int $mg): string
    {
        $chars = mb_str_split($int);
        $n = count($chars);
        if ($n < $g1 + $mg) {
            return $int;
        }
        $g2 = $g2 > 0 ? $g2 : $g1;
        $out = '';
        $pos = 0; // digits from the right
        for ($i = $n - 1; $i >= 0; $i--) {
            if ($pos > 0 && ($pos === $g1 || ($pos > $g1 && ($pos - $g1) % $g2 === 0))) {
                $out = $sep . $out;
            }
            $out = $chars[$i] . $out;
            $pos++;
        }
        return $out;
    }

    public static function localDigits(string $s, array $sym): string
    {
        if ($sym[4] === '0') {
            return $s;
        }
        $map = [];
        $map['0'] = $sym[4];
        for ($i = 1; $i <= 9; $i++) {
            $map[(string)$i] = $sym[17 + $i];
        }
        return strtr($s, $map);
    }

    private static function scientific(__IntlNum $p, array $sym, array $d, bool $neg): string
    {
        $minInt = $p->minInt;
        $maxInt = $p->maxInt;
        if ($d[1] === '') {
            $exp = 0;
            $mant = [false, '', 0];
        } else {
            $engineering = $maxInt > $minInt && $maxInt > 1;
            $pt = $d[2]; // value = 0.d * 10^pt
            if ($engineering) {
                $exp = $pt - 1;
                $exp = (int)(floor($exp / $maxInt) * $maxInt);
            } else {
                $exp = $pt - max(1, $minInt);
            }
            $mant = [false, $d[1], $pt - $exp];
        }
        // significant digits of the mantissa: minInt + maxFrac (0: all)
        $sig = $p->useSig ? $p->maxSig : $minInt + $p->maxFrac;
        if ($sig > 0 && $mant[1] !== '') {
            $before = $mant[2];
            $mant = __IntlDec::roundAt($mant, $sig, $p->roundMode);
            if ($mant[2] > $before && !($maxInt > $minInt && $maxInt > 1)) {
                // 9.99 -> 10.0: renormalize
                $mant[2]--;
                $exp++;
            }
        }
        [$int, $frac] = __IntlDec::split($mant);
        $minFrac = $p->useSig ? max(0, $p->minSig - strlen($int)) : $p->minFrac;
        if (strlen($frac) < $minFrac) {
            $frac .= str_repeat('0', $minFrac - strlen($frac));
        }
        $s = self::localDigits($int, $sym) . ($frac !== '' ? $sym[0] . self::localDigits($frac, $sym) : '');
        $e = (string)abs($exp);
        if (strlen($e) < $p->expDigits) {
            $e = str_repeat('0', $p->expDigits - strlen($e)) . $e;
        }
        $e = self::localDigits($e, $sym);
        return $s . $sym[11] . ($exp < 0 ? $sym[6] : ($p->expSign ? $sym[7] : '')) . $e;
    }

    /** expands a pattern affix: quotes, %, ‰, ¤, -, + */
    public static function affix(string $a, array $sym, string $curSymbol, string $curCode): string
    {
        if ($a === '') {
            return '';
        }
        $out = '';
        $n = strlen($a);
        $q = false;
        for ($i = 0; $i < $n; $i++) {
            $c = $a[$i];
            if ($c === "'") {
                if ($i + 1 < $n && $a[$i + 1] === "'") {
                    $out .= "'";
                    $i++;
                } else {
                    $q = !$q;
                }
                continue;
            }
            if ($q) {
                $out .= $c;
                continue;
            }
            if ($c === '%') {
                $out .= $sym[3];
            } elseif ($c === '-') {
                $out .= $sym[6];
            } elseif ($c === '+') {
                $out .= $sym[7];
            } elseif (substr($a, $i, 3) === "\u{2030}") {
                $out .= $sym[12];
                $i += 2;
            } elseif (substr($a, $i, 2) === "\u{00A4}") {
                $k = 1;
                while (substr($a, $i + 2 * $k, 2) === "\u{00A4}") {
                    $k++;
                }
                $out .= $k === 2 || $k === 3 ? $curCode : $curSymbol;
                $i += 2 * $k - 1;
            } else {
                $out .= $c;
            }
        }
        return $out;
    }
}

/** ICU rule-based number format (spellout, ordinal, duration) interpreting the CLDR rule text */
final class __IntlRbnf
{
    /** name => ['rules' => list, 'neg' => ?rule, 'xx' => ?rule, '0x' => ?rule, 'x0' => ?rule, 'inf' => ?rule, 'nan' => ?rule, 'frac' => bool] */
    public array $sets = [];
    public array $order = [];
    private static array $cache = [];

    public function __construct(string $rules, private string $lang, private string $locale)
    {
        $cur = null;
        foreach (explode("\n", $rules) as $line) {
            if ($line === '') {
                continue;
            }
            if (preg_match('/^(%%?[\w-]+):$/u', $line, $m)) {
                $cur = $m[1];
                $this->sets[$cur] = ['rules' => [], 'neg' => null, 'xx' => null, '0x' => null, 'x0' => null, 'inf' => null, 'nan' => null, 'frac' => false];
                $this->order[] = $cur;
                continue;
            }
            if ($cur === null) {
                continue;
            }
            $this->addRule($cur, rtrim($line, ';'));
        }
        // rule sets referenced as >%set> from fraction rules are fraction rule sets
        foreach ($this->sets as $name => $set) {
            foreach (['xx', '0x'] as $k) {
                if ($set[$k] !== null) {
                    foreach ($set[$k]['parts'] as $part) {
                        if (is_array($part) && $part['t'] === '>' && $part['set'] !== '' && $part['set'] !== $name && $part['set'][0] === '%' && isset($this->sets[$part['set']])) {
                            $this->sets[$part['set']]['frac'] = true;
                        }
                    }
                }
            }
        }
    }

    public static function forLocale(string $locale, string $kind): array
    {
        $id = __IntlData::resolve($locale);
        $key = "$id/$kind";
        if (!isset(self::$cache[$key])) {
            $d = __IntlData::get($id);
            [$default, $text] = $d['num']['rbnf'][$kind];
            self::$cache[$key] = [new self($text, __IntlData::lang($id), $id), $default];
        }
        return self::$cache[$key];
    }

    private function addRule(string $set, string $line): void
    {
        $colon = strpos($line, ':');
        $desc = trim(substr($line, 0, $colon));
        $body = ltrim(substr($line, $colon + 1));
        if (str_starts_with($body, "'")) {
            $body = substr($body, 1);
        }
        $rule = ['base' => 0, 'div' => 1, 'parts' => $this->parseBody($body), 'text' => $body];
        switch ($desc) {
            case '-x':
                $this->sets[$set]['neg'] = $rule;
                return;
            case 'x.x': case 'x,x':
                $this->sets[$set]['xx'] = $rule;
                return;
            case '0.x': case '0,x':
                $this->sets[$set]['0x'] = $rule;
                return;
            case 'x.0': case 'x,0':
                $this->sets[$set]['x0'] = $rule;
                return;
            case 'Inf':
                $this->sets[$set]['inf'] = $rule;
                return;
            case 'NaN':
                $this->sets[$set]['nan'] = $rule;
                return;
        }
        $radix = 10;
        $gt = strlen($desc) - strlen(rtrim($desc, '>'));
        $desc = rtrim($desc, '>');
        if (str_contains($desc, '/')) {
            [$b, $r] = explode('/', $desc, 2);
            $radix = (int)preg_replace('/\D/', '', $r);
            $desc = $b;
        }
        $base = (int)preg_replace('/\D/', '', $desc);
        $exp = 0;
        if ($base > 0) {
            $exp = (int)floor(log($base) / log($radix));
            if ($radix ** ($exp + 1) <= $base) {
                $exp++;
            } elseif ($radix ** $exp > $base) {
                $exp--;
            }
        }
        $exp -= $gt;
        $rule['base'] = $base;
        $rule['div'] = $exp > 0 ? (int)($radix ** $exp) : 1;
        $rule['idx'] = count($this->sets[$set]['rules']);
        $this->sets[$set]['rules'][] = $rule;
    }

    /** literal strings and substitutions ['t' => '<'|'>'|'='|'>>>', 'set' => name|'' (same)|pattern] and optional groups */
    private function parseBody(string $body): array
    {
        $parts = [];
        $n = strlen($body);
        $lit = '';
        $stack = [];
        for ($i = 0; $i < $n; $i++) {
            $c = $body[$i];
            if ($c === '[') {
                if ($lit !== '') {
                    $parts[] = $lit;
                    $lit = '';
                }
                $stack[] = $parts;
                $parts = [];
                continue;
            }
            if ($c === ']' && $stack) {
                if ($lit !== '') {
                    $parts[] = $lit;
                    $lit = '';
                }
                $inner = $parts;
                $parts = array_pop($stack);
                $parts[] = ['t' => '[', 'parts' => $inner];
                continue;
            }
            if ($c === '$' && $i + 1 < $n && $body[$i + 1] === '(') {
                $end = strpos($body, ')$', $i);
                if ($end !== false) {
                    if ($lit !== '') {
                        $parts[] = $lit;
                        $lit = '';
                    }
                    $spec = substr($body, $i + 2, $end - $i - 2);
                    $comma = strpos($spec, ',');
                    $type = substr($spec, 0, $comma);
                    $forms = [];
                    preg_match_all('/(\w+)\{([^}]*)\}/u', substr($spec, $comma + 1), $mm, PREG_SET_ORDER);
                    foreach ($mm as $f) {
                        $forms[$f[1]] = $f[2];
                    }
                    $parts[] = ['t' => '$', 'type' => $type, 'forms' => $forms];
                    $i = $end + 1;
                    continue;
                }
            }
            if ($c === '<' || $c === '>' || $c === '=') {
                $close = strpos($body, $c, $i + 1);
                if ($close === false) {
                    $lit .= $c;
                    continue;
                }
                if ($lit !== '') {
                    $parts[] = $lit;
                    $lit = '';
                }
                $inner = substr($body, $i + 1, $close - $i - 1);
                $t = $c;
                $i = $close;
                if ($c === '>' && $inner === '' && $i + 1 < $n && $body[$i + 1] === '>') {
                    $t = '>>>';
                    $i++;
                }
                $parts[] = ['t' => $t, 'set' => $inner];
                continue;
            }
            $lit .= $c;
        }
        if ($lit !== '') {
            $parts[] = $lit;
        }
        return $parts;
    }

    public function format(int|float $n, string $set): string
    {
        if (!isset($this->sets[$set])) {
            $set = $this->order[0] ?? '';
        }
        return $this->fmtSet($n, $set);
    }

    private function fmtSet(int|float $n, string $set): string
    {
        $s = $this->sets[$set];
        if (is_float($n)) {
            if (is_nan($n)) {
                return $s['nan'] !== null ? $this->apply($s['nan'], $n, $set, 'x') : 'NaN';
            }
            if (is_infinite($n)) {
                if ($n < 0 && $s['neg'] !== null) {
                    return $this->apply($s['neg'], -$n, $set, 'neg');
                }
                return $s['inf'] !== null ? $this->apply($s['inf'], $n, $set, 'x') : "\u{221E}";
            }
        }
        if ($n < 0) {
            if ($s['neg'] !== null) {
                return $this->apply($s['neg'], -$n, $set, 'neg');
            }
            // no negative rule: the rule for |n| is applied to n itself (as ICU does)
            $rule = $this->findRule($s['rules'], is_float($n) ? floor(-$n + 0.5) : -$n);
            if ($rule === null) {
                return (string)$n;
            }
            return $this->apply($rule, $n, $set, 'int');
        }
        if (is_float($n) && $n != floor($n)) {
            if ($n < 1 && $s['0x'] !== null) {
                return $this->apply($s['0x'], $n, $set, 'frac');
            }
            if ($s['xx'] !== null) {
                return $this->apply($s['xx'], $n, $set, 'frac');
            }
            // no fraction rule: the rule for the rounded value, applied to the full value
            $rule = $this->findRule($s['rules'], floor($n + 0.5));
            if ($rule === null) {
                return (string)$n;
            }
            return $this->apply($rule, $n, $set, 'int');
        }
        if (is_float($n)) {
            if ($s['x0'] !== null) {
                return $this->apply($s['x0'], $n, $set, 'frac');
            }
            if (abs($n) < 9.2e18) {
                $n = (int)$n;
            }
        }
        $rule = $this->findRule($s['rules'], $n);
        if ($rule === null) {
            return (string)$n;
        }
        return $this->apply($rule, $n, $set, 'int');
    }

    private function findRule(array $rules, int|float $n): ?array
    {
        $lo = 0;
        $hi = count($rules);
        while ($lo < $hi) {
            $mid = intdiv($lo + $hi, 2);
            if ($rules[$mid]['base'] == $n) {
                $lo = $mid + 1;
                break;
            }
            if ($rules[$mid]['base'] > $n) {
                $hi = $mid;
            } else {
                $lo = $mid + 1;
            }
        }
        if ($lo === 0) {
            return null;
        }
        $r = $rules[$lo - 1];
        // roll back: a rule with a modulus substitution whose base is not a multiple of its divisor is not used for
        // multiples of the divisor
        if ($r['div'] > 1 && self::hasModulus($r['parts']) && fmod((float)$n, $r['div']) == 0 && $r['base'] % $r['div'] !== 0) {
            return $lo >= 2 ? $rules[$lo - 2] : null;
        }
        return $r;
    }

    private static function hasModulus(array $parts): bool
    {
        foreach ($parts as $p) {
            if (is_array($p) && ($p['t'] === '>' || $p['t'] === '>>>' || ($p['t'] === '[' && self::hasModulus($p['parts'])))) {
                return true;
            }
        }
        return false;
    }

    /** kind: int (normal rule), neg (-x), frac (x.x, 0.x, x.0), x (Inf/NaN), fset (rule of a fraction rule set) */
    private function apply(array $rule, int|float $n, string $set, string $kind, float $fracValue = 0.0): string
    {
        return $this->applyParts($rule['parts'], $rule, $n, $set, $kind, $fracValue);
    }

    private function applyParts(array $parts, array $rule, int|float $n, string $set, string $kind, float $fracValue): string
    {
        $out = '';
        $div = $rule['div'];
        foreach ($parts as $p) {
            if (is_string($p)) {
                $out .= $p;
                continue;
            }
            switch ($p['t']) {
                case '[':
                    // optional text: left out when the number is a multiple of the divisor (no remainder)
                    if ($kind === 'int') {
                        if (fmod((float)$n, $div) == 0) {
                            break;
                        }
                    } elseif ($kind === 'frac') {
                        if ($n == floor($n) || ($rule === ($this->sets[$set]['0x'] ?? null) && false)) {
                            break;
                        }
                        if (floor($n) == 0 && self::hasLess($p['parts'])) {
                            break;
                        }
                    } elseif ($kind === 'fset') {
                        if (round($fracValue * $rule['base']) == 1 && false) {
                            break;
                        }
                    }
                    $out .= $this->applyParts($p['parts'], $rule, $n, $set, $kind, $fracValue);
                    break;
                case '$':
                    if ($kind === 'fset') {
                        $num = round($fracValue * $rule['base']);
                    } elseif (is_float($n) && $n >= 0 && $n < 1) {
                        $num = floor($n * $div + 0.5);
                    } else {
                        // ICU truncates the value to an integer for the plural selection
                        $num = $n / $div;
                        $num = $num < 0 ? ceil($num) : floor($num);
                    }
                    $num = is_float($num) && $num == floor($num) && abs($num) < 9e18 ? (int)$num : $num;
                    $cat = $p['type'] === 'ordinal' ? __IntlPlural::ordinal($this->lang, $num) : __IntlPlural::cardinal($this->lang, $num);
                    $out .= $p['forms'][$cat] ?? ($p['forms']['other'] ?? '');
                    break;
                case '<':
                    if ($kind === 'frac') {
                        $out .= $this->sub($p['set'], floor($n), $set);
                    } elseif ($kind === 'fset') {
                        $out .= $this->sub($p['set'], (int)round($fracValue * $rule['base']), $set);
                    } else {
                        $q = is_int($n) && $n >= 0 ? intdiv($n, $div) : floor($n / $div);
                        $out .= $this->sub($p['set'], $q, $set);
                    }
                    break;
                case '>':
                case '>>>':
                    if ($kind === 'neg') {
                        $out .= $this->sub($p['set'], $n, $set);
                    } elseif ($kind === 'frac') {
                        $out .= $this->fraction($p, $n, $set, str_ends_with($out, ' '));
                    } else {
                        $r = is_int($n) ? $n % $div : fmod($n, $div);
                        if ($p['t'] === '>>>') {
                            // bypass the rule search: the rule before this one
                            $idx = $rule['idx'] ?? 0;
                            $prev = $idx > 0 ? $this->sets[$set]['rules'][$idx - 1] : null;
                            $out .= $prev !== null ? $this->apply($prev, $r, $set, 'int') : (string)$r;
                        } else {
                            $out .= $this->sub($p['set'], $r, $set);
                        }
                    }
                    break;
                case '=':
                    $out .= $this->sub($p['set'], $kind === 'fset' ? $fracValue : $n, $set);
                    break;
            }
        }
        return $out;
    }

    private static function hasLess(array $parts): bool
    {
        foreach ($parts as $p) {
            if (is_array($p) && $p['t'] === '<') {
                return true;
            }
        }
        return false;
    }

    /** a substitution: '' = the same rule set, %name = a rule set, otherwise a decimal pattern */
    private function sub(string $target, int|float $v, string $set): string
    {
        if (is_float($v) && $v == floor($v) && abs($v) < 9e18) {
            $v = (int)$v;
        }
        if ($target === '') {
            return $this->fmtSet($v, $set);
        }
        if ($target[0] === '%') {
            if (!isset($this->sets[$target])) {
                return (string)$v;
            }
            if ($this->sets[$target]['frac']) {
                return $this->fmtFractionSet($target, (float)$v);
            }
            return $this->fmtSet($v, $target);
        }
        // a decimal pattern (=#,##0=, =0=)
        $p = __IntlNum::parse($target);
        if ($p === null) {
            return (string)$v;
        }
        $d = __IntlData::get($this->locale);
        return __IntlFmt::format($p, $d['num']['sym'], $v, '', '', $d['num']['mg'] ?? 1);
    }

    /** the fraction part of a fraction rule (x.x: >> digit by digit, or >%set> a fraction rule set) */
    private function fraction(array $p, int|float $n, string $set, bool $spaces = true): string
    {
        $frac = $n - floor($n);
        $target = $p['set'];
        if ($target === '' || $target === $set || $p['t'] === '>>>') {
            $d = __IntlDec::fromNumber((float)$n);
            [, $digits] = __IntlDec::split($d);
            $words = [];
            for ($i = 0; $i < strlen($digits); $i++) {
                $words[] = $this->fmtSet((int)$digits[$i], $set);
            }
            return implode($p['t'] === '>>>' || !$spaces ? '' : ' ', $words);
        }
        if ($target[0] === '%' && isset($this->sets[$target])) {
            return $this->fmtFractionSet($target, $frac);
        }
        return $this->sub($target, $frac, $set);
    }

    /** a fraction rule set: the rule whose base (denominator) best fits the fraction */
    private function fmtFractionSet(string $name, float $f): string
    {
        $rules = $this->sets[$name]['rules'];
        if (!$rules) {
            return '';
        }
        $lcm = 1;
        foreach ($rules as $r) {
            if ($r['base'] > 0) {
                $lcm = self::lcm($lcm, $r['base']);
            }
        }
        $numerator = (int)round($f * $lcm);
        $best = 0;
        $diff = PHP_INT_MAX;
        foreach ($rules as $i => $r) {
            if ($r['base'] <= 0) {
                continue;
            }
            $t = ($numerator * $r['base']) % $lcm;
            if ($lcm - $t < $t) {
                $t = $lcm - $t;
            }
            if ($t < $diff) {
                $diff = $t;
                $best = $i;
                if ($diff === 0) {
                    break;
                }
            }
        }
        if ($best + 1 < count($rules) && $rules[$best + 1]['base'] === $rules[$best]['base']) {
            $num = round($f * $rules[$best]['base']);
            if ($num < 1 || $num >= 2) {
                $best++;
            }
        }
        return $this->apply($rules[$best], 0, $name, 'fset', $f);
    }

    private static function lcm(int $a, int $b): int
    {
        $x = $a;
        $y = $b;
        while ($y !== 0) {
            [$x, $y] = [$y, $x % $y];
        }
        return intdiv($a, $x) * $b;
    }

    /** public rule set names (%name, not %%name) */
    public function publicSets(): array
    {
        return array_values(array_filter($this->order, fn ($n) => !str_starts_with($n, '%%')));
    }
}

class NumberFormatter
{
    public const PATTERN_DECIMAL = 0;
    public const DECIMAL = 1;
    public const CURRENCY = 2;
    public const PERCENT = 3;
    public const SCIENTIFIC = 4;
    public const SPELLOUT = 5;
    public const ORDINAL = 6;
    public const DURATION = 7;
    public const PATTERN_RULEBASED = 9;
    public const IGNORE = 0;
    public const CURRENCY_ACCOUNTING = 12;
    public const DEFAULT_STYLE = 1;
    public const ROUND_CEILING = 0;
    public const ROUND_FLOOR = 1;
    public const ROUND_DOWN = 2;
    public const ROUND_UP = 3;
    public const ROUND_HALFEVEN = 4;
    public const ROUND_HALFDOWN = 5;
    public const ROUND_HALFUP = 6;
    public const PAD_BEFORE_PREFIX = 0;
    public const PAD_AFTER_PREFIX = 1;
    public const PAD_BEFORE_SUFFIX = 2;
    public const PAD_AFTER_SUFFIX = 3;
    public const PARSE_INT_ONLY = 0;
    public const GROUPING_USED = 1;
    public const DECIMAL_ALWAYS_SHOWN = 2;
    public const MAX_INTEGER_DIGITS = 3;
    public const MIN_INTEGER_DIGITS = 4;
    public const INTEGER_DIGITS = 5;
    public const MAX_FRACTION_DIGITS = 6;
    public const MIN_FRACTION_DIGITS = 7;
    public const FRACTION_DIGITS = 8;
    public const MULTIPLIER = 9;
    public const GROUPING_SIZE = 10;
    public const ROUNDING_MODE = 11;
    public const ROUNDING_INCREMENT = 12;
    public const FORMAT_WIDTH = 13;
    public const PADDING_POSITION = 14;
    public const SECONDARY_GROUPING_SIZE = 15;
    public const SIGNIFICANT_DIGITS_USED = 16;
    public const MIN_SIGNIFICANT_DIGITS = 17;
    public const MAX_SIGNIFICANT_DIGITS = 18;
    public const LENIENT_PARSE = 19;
    public const POSITIVE_PREFIX = 0;
    public const POSITIVE_SUFFIX = 1;
    public const NEGATIVE_PREFIX = 2;
    public const NEGATIVE_SUFFIX = 3;
    public const PADDING_CHARACTER = 4;
    public const CURRENCY_CODE = 5;
    public const DEFAULT_RULESET = 6;
    public const PUBLIC_RULESETS = 7;
    public const DECIMAL_SEPARATOR_SYMBOL = 0;
    public const GROUPING_SEPARATOR_SYMBOL = 1;
    public const PATTERN_SEPARATOR_SYMBOL = 2;
    public const PERCENT_SYMBOL = 3;
    public const ZERO_DIGIT_SYMBOL = 4;
    public const DIGIT_SYMBOL = 5;
    public const MINUS_SIGN_SYMBOL = 6;
    public const PLUS_SIGN_SYMBOL = 7;
    public const CURRENCY_SYMBOL = 8;
    public const INTL_CURRENCY_SYMBOL = 9;
    public const MONETARY_SEPARATOR_SYMBOL = 10;
    public const EXPONENTIAL_SYMBOL = 11;
    public const PERMILL_SYMBOL = 12;
    public const PAD_ESCAPE_SYMBOL = 13;
    public const INFINITY_SYMBOL = 14;
    public const NAN_SYMBOL = 15;
    public const SIGNIFICANT_DIGIT_SYMBOL = 16;
    public const MONETARY_GROUPING_SEPARATOR_SYMBOL = 17;
    public const TYPE_DEFAULT = 0;
    public const TYPE_INT32 = 1;
    public const TYPE_INT64 = 2;
    public const TYPE_DOUBLE = 3;
    public const TYPE_CURRENCY = 4;

    private string $locale = '';
    private string $dataId = 'en';
    private int $style = 1;
    private ?__IntlNum $num = null;
    private array $sym = [];
    private string $pattern = '';
    private string $currency = 'XXX';
    private string $curSym = "\u{00A4}";
    private bool $patternDirty = false;
    private ?__IntlRbnf $rbnf = null;
    private string $ruleset = '';
    private bool $lenient = false;
    private bool $parseIntOnly = false;
    private int $errCode = 0;
    private string $errMsg = 'U_ZERO_ERROR';
    private bool $fracSet = false;

    public function __construct(string $locale, int $style, ?string $pattern = null)
    {
        if (!$this->init($locale, $style, $pattern)) {
            throw new IntlException('NumberFormatter::__construct(): number formatter creation failed');
        }
    }

    public static function create(string $locale, int $style, ?string $pattern = null): ?NumberFormatter
    {
        try {
            return new NumberFormatter($locale, $style, $pattern);
        } catch (IntlException) {
            __Intl::error(1, 'numfmt_create: number formatter creation failed');
            return null;
        }
    }

    private function init(string $locale, int $style, ?string $pattern): bool
    {
        if ($locale === '') {
            $locale = __Intl::defaultLocale();
        }
        $this->locale = $locale;
        $this->dataId = __IntlData::resolve($locale);
        $this->style = $style;
        $d = __IntlData::get($this->dataId);
        $num = $d['num'];
        $this->sym = $num['sym'];
        $kw = __Intl::keywords($locale);
        $region = __Intl::parse($locale)['region'];
        $g = __IntlData::global();
        if (isset($kw['currency'])) {
            $this->currency = strtoupper($kw['currency']);
        } elseif ($region !== '' && isset($g['regcur'][$region])) {
            $this->currency = $g['regcur'][$region];
        } elseif ($this->dataId === 'en_US_POSIX') {
            $this->currency = 'USD';
        } else {
            $this->currency = 'XXX';
        }
        $this->curSym = $this->currencySymbol($this->currency);
        if ($this->currency !== 'XXX' || isset($kw['currency'])) {
            $this->sym[8] = $this->curSym;
            $this->sym[9] = $this->currency;
        }
        $pat = match ($style) {
            self::PATTERN_DECIMAL => $pattern ?? '',
            self::DECIMAL => $num['pat']['dec'],
            self::CURRENCY => $num['pat']['cur'],
            self::PERCENT => $num['pat']['pct'],
            self::SCIENTIFIC => $num['pat']['sci'],
            self::CURRENCY_ACCOUNTING => $num['pat']['acc'],
            self::SPELLOUT, self::ORDINAL, self::DURATION, self::PATTERN_RULEBASED => null,
            default => false,
        };
        if ($pat === false) {
            return false;
        }
        if ($pat === null) {
            $kind = match ($style) { self::SPELLOUT => 'spell', self::ORDINAL => 'ord', self::DURATION => 'dur', default => '' };
            if ($kind === '') {
                if ($pattern === null || $pattern === '') {
                    return false;
                }
                $this->rbnf = new __IntlRbnf($pattern, __IntlData::lang($this->dataId), $this->dataId);
                $this->ruleset = $this->rbnf->publicSets()[0] ?? ($this->rbnf->order[0] ?? '');
                $this->pattern = $pattern;
            } else {
                [$this->rbnf, $this->ruleset] = __IntlRbnf::forLocale($this->dataId, $kind);
                $this->pattern = $num['rbnf'][$kind][1];
            }
            $this->num = __IntlNum::parse('#,##0.###');
            return true;
        }
        if ($style !== self::PATTERN_DECIMAL && $pattern !== null && $pattern !== '') {
            $pat = $pattern;
        }
        return $this->applyPattern($pat);
    }

    private function applyPattern(string $pat): bool
    {
        $n = __IntlNum::parse($pat);
        if ($n === null) {
            return false;
        }
        $n->minGrouping = 1;
        if ($n->currencyPattern) {
            $digits = $this->currencyDigits($this->currency);
            $n->minFrac = $n->maxFrac = $digits;
        }
        $this->num = $n;
        $this->pattern = $pat;
        return true;
    }

    private function currencyDigits(string $code): int
    {
        $g = __IntlData::global();
        return $g['curdig'][$code] ?? 2;
    }

    private function currencySymbol(string $code): string
    {
        $d = __IntlData::get($this->dataId);
        return $d['num']['cur'][$code] ?? $code;
    }

    private function setError(int $code, string $msg): void
    {
        $this->errCode = $code;
        $this->errMsg = $code === 0 ? 'U_ZERO_ERROR' : "$msg: " . intl_error_name($code);
        __Intl::$code = $code;
        __Intl::$msg = $this->errMsg;
    }

    private function clearError(): void
    {
        $this->errCode = 0;
        $this->errMsg = 'U_ZERO_ERROR';
        __Intl::ok();
    }

    public function format(int|float $num, int $type = self::TYPE_DEFAULT): string|false
    {
        $this->clearError();
        if ($type === self::TYPE_CURRENCY) {
            trigger_error('NumberFormatter::format(): Unsupported format type 4', E_USER_WARNING);
            return false;
        }
        if ($type === self::TYPE_INT32) {
            $num = (int)$num;
            if ($num > 2147483647 || $num < -2147483648) {
                $num = (int)(($num + 2147483648) % 4294967296) - 2147483648;
            }
        } elseif ($type === self::TYPE_INT64) {
            $num = (int)$num;
        } elseif ($type === self::TYPE_DOUBLE) {
            $num = (float)$num;
        }
        if ($this->rbnf !== null) {
            return $this->rbnf->format($num, $this->ruleset);
        }
        return __IntlFmt::format($this->num, $this->sym, $num, $this->curSym, $this->currency, $this->minGroupingDigits());
    }

    private function minGroupingDigits(): int
    {
        return __IntlData::get($this->dataId)['num']['mg'] ?? 1;
    }

    public function formatCurrency(float $amount, string $currency): string|false
    {
        $this->clearError();
        $code = strtoupper($currency);
        $n = clone $this->num;
        if ($n->currencyPattern) {
            $digits = $this->currencyDigits($code);
            if (!$this->fracSet) {
                $n->minFrac = $n->maxFrac = $digits;
            }
        }
        return __IntlFmt::format($n, $this->sym, $amount, $this->currencySymbol($code), $code, $this->minGroupingDigits());
    }

    public function parse(string $string, int $type = self::TYPE_DOUBLE, &$offset = null): int|float|false
    {
        $this->clearError();
        $start = $offset === null ? 0 : (int)$offset;
        $r = $this->doParse($string, $start, false);
        if ($r === null) {
            $this->setError(9, 'Number parsing failed');
            return false;
        }
        [$v, $end] = $r;
        if ($offset !== null || func_num_args() >= 3) {
            $offset = $end;
        }
        if ($type === self::TYPE_INT32 || $type === self::TYPE_INT64) {
            if ($type === self::TYPE_INT32 && ($v > 2147483647 || $v < -2147483648)) {
                return $v > 0 ? 2147483647 : -2147483648;
            }
            return (int)$v;
        }
        if ($type === self::TYPE_CURRENCY) {
            trigger_error('NumberFormatter::parse(): Unsupported format type 4', E_USER_WARNING);
            return false;
        }
        return (float)$v;
    }

    public function parseCurrency(string $string, &$currency, &$offset = null): float|false
    {
        $this->clearError();
        $start = $offset === null ? 0 : (int)$offset;
        $r = $this->doParse($string, $start, true);
        if ($r === null) {
            $this->setError(9, 'Number parsing failed');
            return false;
        }
        [$v, $end, $cur] = $r;
        $currency = $cur ?? $this->currency;
        if (func_num_args() >= 3) {
            $offset = $end;
        }
        return (float)$v;
    }

    /** [value, end offset (characters), currency code|null] or null */
    private function doParse(string $s, int $start, bool $wantCurrency): ?array
    {
        $chars = mb_str_split($s);
        $str = implode('', array_slice($chars, $start));
        if ($this->rbnf !== null) {
            return $this->parseRbnf($str, $start, count($chars));
        }
        $sym = $this->sym;
        $n = $this->num;
        $curSym = $sym[8];
        $cands = [];
        // try the negative and positive affixes (longest match first)
        $pp = $n->tPosPrefix ?? __IntlFmt::affix($n->posPrefix, $sym, $curSym, $this->currency);
        $ps = $n->tPosSuffix ?? __IntlFmt::affix($n->posSuffix, $sym, $curSym, $this->currency);
        if ($n->negPrefix !== null) {
            $np = __IntlFmt::affix($n->negPrefix, $sym, $curSym, $this->currency);
            $ns = __IntlFmt::affix($n->negSuffix ?? '', $sym, $curSym, $this->currency);
        } else {
            $np = $sym[6] . $pp;
            $ns = $ps;
        }
        $np = $n->tNegPrefix ?? $np;
        $ns = $n->tNegSuffix ?? $ns;
        $variants = [[true, $np, $ns], [false, $pp, $ps]];
        $currencyCode = null;
        $best = null;
        foreach ($variants as [$neg, $pre, $suf]) {
            $body = $str;
            $consumed = 0;
            $preT = self::looseTrim($pre);
            if ($pre !== '') {
                if (str_starts_with($body, $pre)) {
                    $body = substr($body, strlen($pre));
                    $consumed += mb_strlen($pre);
                } elseif ($preT !== '' && str_starts_with($body, $preT)) {
                    $body = substr($body, strlen($preT));
                    $consumed += mb_strlen($preT);
                } elseif ($neg && $n->negPrefix === null && str_starts_with($body, '-' . $pp)) {
                    $body = substr($body, strlen('-' . $pp));
                    $consumed += mb_strlen('-' . $pp);
                } elseif ($neg) {
                    continue;
                } elseif (trim($pre, " \u{00A0}\u{202F}\u{200F}\u{200E}\u{061C}") !== '' && !$wantCurrency) {
                    continue;
                }
            }
            $num = $this->parseDigits($body, $sym);
            if ($num === null) {
                continue;
            }
            [$value, $len] = $num;
            $consumed += $len;
            $rest = substr($body, strlen(implode('', array_slice(mb_str_split($body), 0, $len))));
            if ($suf !== '') {
                $sufT = self::looseTrim($suf);
                if (str_starts_with($rest, $suf)) {
                    $consumed += mb_strlen($suf);
                } elseif ($sufT !== '' && str_starts_with(ltrim($rest, " \u{00A0}"), $sufT)) {
                    $consumed += mb_strlen($rest) - mb_strlen(ltrim($rest, " \u{00A0}")) + mb_strlen($sufT);
                } elseif ($neg && $n->negSuffix !== null) {
                    continue;
                } elseif (trim($suf) !== '' && !$wantCurrency) {
                    if (!(str_contains($suf, $sym[3]) && $rest === '')) {
                        continue;
                    }
                }
            }
            if ($n->multiplier !== 1) {
                $value = $value / $n->multiplier;
            }
            $best = [$neg ? -$value : $value, $start + $consumed, $currencyCode];
            break;
        }
        return $best;
    }

    private static function looseTrim(string $s): string
    {
        return trim($s, " \u{00A0}\u{202F}");
    }

    /** [value, characters used] of a localized number at the start of $s */
    private function parseDigits(string $s, array $sym): ?array
    {
        $chars = mb_str_split($s);
        $digitMap = ['0' => 0, '1' => 1, '2' => 2, '3' => 3, '4' => 4, '5' => 5, '6' => 6, '7' => 7, '8' => 8, '9' => 9];
        $digitMap[$sym[4]] = 0;
        for ($i = 1; $i <= 9; $i++) {
            $digitMap[$sym[17 + $i]] = $i;
        }
        $dec = $this->num->currencyPattern ? $sym[10] : $sym[0];
        $grp = $this->num->currencyPattern ? $sym[17] : $sym[1];
        $grpAlt = [$grp];
        if ($grp === "\u{00A0}" || $grp === "\u{202F}" || $grp === ' ') {
            $grpAlt = [' ', "\u{00A0}", "\u{202F}"];
        }
        $int = '';
        $frac = '';
        $seenDec = false;
        $i = 0;
        $n = count($chars);
        $used = 0;
        $any = false;
        if ($n > 0 && $chars[0] === $sym[14]) {
            return [INF, 1];
        }
        if ($n >= 1 && str_starts_with($s, $sym[15])) {
            return [NAN, mb_strlen($sym[15])];
        }
        while ($i < $n) {
            $c = $chars[$i];
            if (isset($digitMap[$c])) {
                if ($seenDec) {
                    $frac .= $digitMap[$c];
                } else {
                    $int .= $digitMap[$c];
                }
                $any = true;
                $i++;
                $used = $i;
                continue;
            }
            if (!$seenDec && $c === $dec && !$this->parseIntOnly) {
                $seenDec = true;
                $i++;
                if ($any) {
                    $used = $i;
                }
                continue;
            }
            if (!$seenDec && $this->num->grouping && in_array($c, $grpAlt, true) && $any && $i + 1 < $n && isset($digitMap[$chars[$i + 1]])) {
                $i++;
                continue;
            }
            if (($c === $sym[11] || $c === 'E') && $any && $i + 1 < $n) {
                $j = $i + 1;
                $esign = 1;
                if ($chars[$j] === '-' || $chars[$j] === $sym[6]) {
                    $esign = -1;
                    $j++;
                } elseif ($chars[$j] === '+' || $chars[$j] === $sym[7]) {
                    $j++;
                }
                $e = '';
                while ($j < $n && isset($digitMap[$chars[$j]])) {
                    $e .= $digitMap[$chars[$j]];
                    $j++;
                }
                if ($e !== '') {
                    $v = (float)(($int === '' ? '0' : $int) . '.' . $frac) * (10 ** ($esign * (int)$e));
                    return [$v, $j];
                }
            }
            break;
        }
        if (!$any) {
            return null;
        }
        $str = ($int === '' ? '0' : $int) . ($frac !== '' ? '.' . $frac : '');
        $v = $frac === '' && strlen(ltrim($int, '0')) < 19 ? (int)$int : (float)$str;
        return [$v, $used];
    }

    private function parseRbnf(string $s, int $start, int $total): ?array
    {
        // spelled-out numbers: try every value the formatter can produce for small numbers (rarely used)
        $t = mb_strtolower(trim($s));
        for ($i = 0; $i <= 10000; $i++) {
            if (mb_strtolower($this->rbnf->format($i, $this->ruleset)) === $t) {
                return [$i, $total];
            }
        }
        $d = $this->parseDigits($s, $this->sym);
        return $d === null ? null : [$d[0], $start + $d[1]];
    }

    public function setAttribute(int $attribute, int|float $value): bool
    {
        $this->clearError();
        $n = $this->num;
        if ($attribute !== self::PARSE_INT_ONLY && $attribute !== self::LENIENT_PARSE && $attribute !== self::ROUNDING_MODE) {
            $this->patternDirty = true;
        }
        $v = (int)$value;
        switch ($attribute) {
            case self::PARSE_INT_ONLY: $this->parseIntOnly = $v !== 0; break;
            case self::GROUPING_USED: $n->grouping = $v !== 0; if ($n->grouping && $n->g1 === 0) { $n->g1 = 3; } break;
            case self::DECIMAL_ALWAYS_SHOWN: $n->decAlways = $v !== 0; break;
            case self::MAX_INTEGER_DIGITS: $n->maxInt = max(0, $v); $n->minInt = min($n->minInt, $n->maxInt); break;
            case self::MIN_INTEGER_DIGITS: $n->minInt = max(0, $v); $n->maxInt = max($n->maxInt, $n->minInt); break;
            case self::INTEGER_DIGITS: $n->minInt = $n->maxInt = max(0, $v); break;
            case self::MAX_FRACTION_DIGITS: $n->maxFrac = max(0, $v); $n->minFrac = min($n->minFrac, $n->maxFrac); $this->fracSet = true; $n->useSig = false; break;
            case self::MIN_FRACTION_DIGITS: $n->minFrac = max(0, $v); $n->maxFrac = max($n->maxFrac, $n->minFrac); $this->fracSet = true; $n->useSig = false; break;
            case self::FRACTION_DIGITS: $n->minFrac = $n->maxFrac = max(0, $v); $this->fracSet = true; $n->useSig = false; break;
            case self::MULTIPLIER: $n->multiplier = $v; break;
            case self::GROUPING_SIZE: $n->g1 = $v; break;
            case self::ROUNDING_MODE:
                if ($v < 0 || $v > 7) {
                    $this->setError(1, 'Error setting attribute value');
                    return false;
                }
                $n->roundMode = $v;
                break;
            case self::ROUNDING_INCREMENT: $n->roundInc = (float)$value; break;
            case self::FORMAT_WIDTH: $n->padWidth = $v; break;
            case self::PADDING_POSITION: $n->padPos = $v; break;
            case self::SECONDARY_GROUPING_SIZE: $n->g2 = $v; break;
            case self::SIGNIFICANT_DIGITS_USED: $n->useSig = $v !== 0; break;
            case self::MIN_SIGNIFICANT_DIGITS: $n->minSig = max(1, $v); $n->maxSig = max($n->maxSig, $n->minSig); $n->useSig = true; break;
            case self::MAX_SIGNIFICANT_DIGITS: $n->maxSig = max(1, $v); $n->minSig = min($n->minSig, $n->maxSig); $n->useSig = true; break;
            case self::LENIENT_PARSE: $this->lenient = $v !== 0; break;
            default:
                $this->setError(1, 'Error setting attribute value');
                return false;
        }
        return true;
    }

    public function getAttribute(int $attribute): int|float|false
    {
        $this->clearError();
        $n = $this->num;
        return match ($attribute) {
            self::PARSE_INT_ONLY => (int)$this->parseIntOnly,
            self::GROUPING_USED => (int)$n->grouping,
            self::DECIMAL_ALWAYS_SHOWN => (int)$n->decAlways,
            self::MAX_INTEGER_DIGITS => $n->maxInt,
            self::MIN_INTEGER_DIGITS, self::INTEGER_DIGITS => $n->minInt,
            self::MAX_FRACTION_DIGITS => $n->maxFrac,
            self::MIN_FRACTION_DIGITS, self::FRACTION_DIGITS => $n->minFrac,
            self::MULTIPLIER => $n->multiplier,
            self::GROUPING_SIZE => $n->g1,
            self::ROUNDING_MODE => $n->roundMode,
            self::ROUNDING_INCREMENT => $n->roundInc,
            self::FORMAT_WIDTH => $n->padWidth,
            self::PADDING_POSITION => $n->padPos,
            self::SECONDARY_GROUPING_SIZE => $n->g2,
            self::SIGNIFICANT_DIGITS_USED => (int)$n->useSig,
            self::MIN_SIGNIFICANT_DIGITS => $n->minSig,
            self::MAX_SIGNIFICANT_DIGITS => $n->maxSig,
            self::LENIENT_PARSE => (int)$this->lenient,
            default => false,
        };
    }

    public function setTextAttribute(int $attribute, string $value): bool
    {
        $this->clearError();
        $n = $this->num;
        switch ($attribute) {
            case self::POSITIVE_PREFIX: $n->tPosPrefix = $value; break;
            case self::POSITIVE_SUFFIX: $n->tPosSuffix = $value; break;
            case self::NEGATIVE_PREFIX: $n->tNegPrefix = $value; break;
            case self::NEGATIVE_SUFFIX: $n->tNegSuffix = $value; break;
            case self::PADDING_CHARACTER: $n->padChar = mb_substr($value, 0, 1); break;
            case self::CURRENCY_CODE:
                $this->currency = strtoupper($value);
                $this->curSym = $this->currencySymbol($this->currency);
                $this->sym[8] = $this->curSym;
                $this->sym[9] = $this->currency;
                if ($n->currencyPattern && !$this->fracSet) {
                    $n->minFrac = $n->maxFrac = $this->currencyDigits($this->currency);
                }
                break;
            case self::DEFAULT_RULESET:
                if ($this->rbnf === null || !isset($this->rbnf->sets[$value]) || str_starts_with($value, '%%')) {
                    $this->setError(1, 'Error setting text attribute');
                    return false;
                }
                $this->ruleset = $value;
                break;
            default:
                $this->setError(1, 'Error setting text attribute');
                return false;
        }
        return true;
    }

    public function getTextAttribute(int $attribute): string|false
    {
        $this->clearError();
        $n = $this->num;
        $cs = $this->sym[8];
        switch ($attribute) {
            case self::POSITIVE_PREFIX: return $n->tPosPrefix ?? __IntlFmt::affix($n->posPrefix, $this->sym, $cs, $this->currency);
            case self::POSITIVE_SUFFIX: return $n->tPosSuffix ?? __IntlFmt::affix($n->posSuffix, $this->sym, $cs, $this->currency);
            case self::NEGATIVE_PREFIX:
                return $n->tNegPrefix ?? ($n->negPrefix !== null ? __IntlFmt::affix($n->negPrefix, $this->sym, $cs, $this->currency)
                    : $this->sym[6] . __IntlFmt::affix($n->posPrefix, $this->sym, $cs, $this->currency));
            case self::NEGATIVE_SUFFIX:
                return $n->tNegSuffix ?? ($n->negPrefix !== null ? __IntlFmt::affix($n->negSuffix ?? '', $this->sym, $cs, $this->currency)
                    : __IntlFmt::affix($n->posSuffix, $this->sym, $cs, $this->currency));
            case self::PADDING_CHARACTER: return $n->padChar;
            case self::CURRENCY_CODE: return $this->currency;
            case self::DEFAULT_RULESET: return $this->rbnf !== null ? $this->ruleset : false;
            case self::PUBLIC_RULESETS: return $this->rbnf !== null ? implode(';', $this->rbnf->publicSets()) . ';' : false;
        }
        $this->setError(1, 'Error getting text attribute');
        return false;
    }

    public function setSymbol(int $symbol, string $value): bool
    {
        $this->clearError();
        if ($symbol < 0 || $symbol > 28) {
            $this->setError(1, 'Error setting symbol value');
            return false;
        }
        $this->sym[$symbol] = $value;
        return true;
    }

    public function getSymbol(int $symbol): string|false
    {
        $this->clearError();
        if ($symbol < 0 || $symbol > 28) {
            $this->setError(1, 'Error getting symbol value');
            return false;
        }
        return $this->sym[$symbol];
    }

    public function setPattern(string $pattern): bool
    {
        $this->clearError();
        if ($this->rbnf !== null) {
            $this->rbnf = new __IntlRbnf($pattern, __IntlData::lang($this->dataId), $this->dataId);
            $this->ruleset = $this->rbnf->publicSets()[0] ?? '';
            $this->pattern = $pattern;
            return true;
        }
        if (!$this->applyPattern($pattern)) {
            $this->setError(65799, 'Error setting pattern value');
            return false;
        }
        return true;
    }

    public function getPattern(): string|false
    {
        $this->clearError();
        if ($this->patternDirty && $this->rbnf === null) {
            $this->pattern = $this->num->toPattern();
            $this->patternDirty = false;
        }
        return $this->pattern;
    }

    public function getLocale(int $type = 0): string|false
    {
        $this->clearError();
        return __IntlData::actual($this->locale);
    }

    public function getErrorCode(): int
    {
        return $this->errCode;
    }

    public function getErrorMessage(): string
    {
        return $this->errMsg;
    }
}

function numfmt_create(string $locale, int $style, ?string $pattern = null): ?NumberFormatter
{
    return NumberFormatter::create($locale, $style, $pattern);
}

function numfmt_format(NumberFormatter $formatter, int|float $num, int $type = 0): string|false
{
    return $formatter->format($num, $type);
}

function numfmt_parse(NumberFormatter $formatter, string $string, int $type = 3, &$offset = null): int|float|false
{
    if (func_num_args() >= 4) {
        return $formatter->parse($string, $type, $offset);
    }
    return $formatter->parse($string, $type);
}

function numfmt_format_currency(NumberFormatter $formatter, float $amount, string $currency): string|false
{
    return $formatter->formatCurrency($amount, $currency);
}

function numfmt_parse_currency(NumberFormatter $formatter, string $string, &$currency, &$offset = null): float|false
{
    if (func_num_args() >= 4) {
        return $formatter->parseCurrency($string, $currency, $offset);
    }
    return $formatter->parseCurrency($string, $currency);
}

function numfmt_set_attribute(NumberFormatter $formatter, int $attribute, int|float $value): bool
{
    return $formatter->setAttribute($attribute, $value);
}

function numfmt_get_attribute(NumberFormatter $formatter, int $attribute): int|float|false
{
    return $formatter->getAttribute($attribute);
}

function numfmt_set_text_attribute(NumberFormatter $formatter, int $attribute, string $value): bool
{
    return $formatter->setTextAttribute($attribute, $value);
}

function numfmt_get_text_attribute(NumberFormatter $formatter, int $attribute): string|false
{
    return $formatter->getTextAttribute($attribute);
}

function numfmt_set_symbol(NumberFormatter $formatter, int $symbol, string $value): bool
{
    return $formatter->setSymbol($symbol, $value);
}

function numfmt_get_symbol(NumberFormatter $formatter, int $symbol): string|false
{
    return $formatter->getSymbol($symbol);
}

function numfmt_set_pattern(NumberFormatter $formatter, string $pattern): bool
{
    return $formatter->setPattern($pattern);
}

function numfmt_get_pattern(NumberFormatter $formatter): string|false
{
    return $formatter->getPattern();
}

function numfmt_get_locale(NumberFormatter $formatter, int $type = 0): string|false
{
    return $formatter->getLocale($type);
}

function numfmt_get_error_code(NumberFormatter $formatter): int
{
    return $formatter->getErrorCode();
}

function numfmt_get_error_message(NumberFormatter $formatter): string
{
    return $formatter->getErrorMessage();
}

class Locale
{
    public const ACTUAL_LOCALE = 0;
    public const VALID_LOCALE = 1;
    public const DEFAULT_LOCALE = null;
    public const LANG_TAG = 'language';
    public const EXTLANG_TAG = 'extlang';
    public const SCRIPT_TAG = 'script';
    public const REGION_TAG = 'region';
    public const VARIANT_TAG = 'variant';
    public const GRANDFATHERED_LANG_TAG = 'grandfathered';
    public const PRIVATE_TAG = 'private';

    public static function getDefault(): string
    {
        return __Intl::defaultLocale();
    }

    public static function setDefault(string $locale): bool
    {
        __Intl::$default = __Intl::canonicalize($locale);
        return true;
    }

    private static function arg(string $locale): string
    {
        return $locale === '' ? __Intl::defaultLocale() : $locale;
    }

    public static function getPrimaryLanguage(string $locale): ?string
    {
        $p = __Intl::parse(self::arg($locale));
        return $p['grandfathered'] !== null && $p['language'] === '' ? $p['grandfathered'] : $p['language'];
    }

    public static function getScript(string $locale): ?string
    {
        return __Intl::parse(self::arg($locale))['script'];
    }

    public static function getRegion(string $locale): ?string
    {
        return __Intl::parse(self::arg($locale))['region'];
    }

    public static function getKeywords(string $locale): array|false|null
    {
        $kw = __Intl::parse(self::arg($locale))['keywords'];
        return $kw ?: null;
    }

    private static function names(?string $displayLocale): array
    {
        return __IntlData::of($displayLocale === null || $displayLocale === '' ? __Intl::defaultLocale() : $displayLocale)['names'];
    }

    public static function getDisplayLanguage(string $locale, ?string $displayLocale = null): string|false
    {
        $p = __Intl::parse(self::arg($locale));
        $l = $p['language'];
        if ($l === '') {
            return '';
        }
        return self::names($displayLocale)['lang'][$l] ?? $l;
    }

    public static function getDisplayScript(string $locale, ?string $displayLocale = null): string|false
    {
        $s = __Intl::parse(self::arg($locale))['script'];
        if ($s === '') {
            return '';
        }
        return self::names($displayLocale)['script'][$s] ?? $s;
    }

    public static function getDisplayRegion(string $locale, ?string $displayLocale = null): string|false
    {
        $r = __Intl::parse(self::arg($locale))['region'];
        if ($r === '') {
            return '';
        }
        return self::names($displayLocale)['region'][$r] ?? $r;
    }

    public static function getDisplayVariant(string $locale, ?string $displayLocale = null): string|false
    {
        $v = __Intl::parse(self::arg($locale))['variants'];
        return implode(', ', $v);
    }

    public static function getDisplayName(string $locale, ?string $displayLocale = null): string|false
    {
        $locale = self::arg($locale);
        $p = __Intl::parse($locale);
        $names = self::names($displayLocale);
        $lang = $p['language'] === '' ? '' : ($names['lang'][$p['language']] ?? $p['language']);
        $details = [];
        if ($p['script'] !== '') {
            $details[] = $names['sctx'][$p['script']] ?? ($names['script'][$p['script']] ?? $p['script']);
        }
        if ($p['region'] !== '') {
            $details[] = $names['region'][$p['region']] ?? $p['region'];
        }
        foreach ($p['variants'] as $v) {
            $details[] = $v;
        }
        foreach ($p['keywords'] as $k => $v) {
            $details[] = "$k=$v";
        }
        if ($lang === '') {
            return implode(', ', $details);
        }
        if (!$details) {
            return $lang;
        }
        $inner = $details[0];
        for ($i = 1; $i < count($details); $i++) {
            $inner = str_replace(['{0}', '{1}'], [$inner, $details[$i]], $names['sep']);
        }
        return str_replace(['{0}', '{1}'], [$lang, $inner], $names['pat']);
    }

    public static function composeLocale(array $subtags): string|false
    {
        $lang = $subtags[self::LANG_TAG] ?? ($subtags[self::GRANDFATHERED_LANG_TAG] ?? null);
        if (!is_string($lang) || $lang === '') {
            __Intl::error(1, 'locale_compose: parameter array does not contain a language tag');
            return false;
        }
        if (isset($subtags[self::GRANDFATHERED_LANG_TAG])) {
            return $subtags[self::GRANDFATHERED_LANG_TAG];
        }
        $s = $lang;
        $collect = function (string $key) use ($subtags): array {
            $out = [];
            if (isset($subtags[$key])) {
                $out = is_array($subtags[$key]) ? array_values($subtags[$key]) : [$subtags[$key]];
            }
            for ($i = 0; $i < 15; $i++) {
                if (isset($subtags["$key$i"])) {
                    $out[] = $subtags["$key$i"];
                }
            }
            return $out;
        };
        foreach ($collect(self::EXTLANG_TAG) as $e) {
            $s .= "_$e";
        }
        if (isset($subtags[self::SCRIPT_TAG]) && $subtags[self::SCRIPT_TAG] !== '') {
            $s .= '_' . $subtags[self::SCRIPT_TAG];
        }
        if (isset($subtags[self::REGION_TAG]) && $subtags[self::REGION_TAG] !== '') {
            $s .= '_' . $subtags[self::REGION_TAG];
        }
        foreach ($collect(self::VARIANT_TAG) as $v) {
            $s .= "_$v";
        }
        $priv = $collect(self::PRIVATE_TAG);
        if ($priv) {
            $s .= '_x_' . implode('_', $priv);
        }
        __Intl::ok();
        return $s;
    }

    public static function parseLocale(string $locale): ?array
    {
        $locale = self::arg($locale);
        $p = __Intl::parse($locale);
        $out = [];
        if ($p['grandfathered'] !== null) {
            return [self::GRANDFATHERED_LANG_TAG => $p['grandfathered']];
        }
        if ($p['language'] !== '') {
            $out[self::LANG_TAG] = $p['language'];
        }
        foreach ($p['extlang'] as $i => $e) {
            $out[self::EXTLANG_TAG . $i] = $e;
        }
        if ($p['script'] !== '') {
            $out[self::SCRIPT_TAG] = $p['script'];
        }
        if ($p['region'] !== '') {
            $out[self::REGION_TAG] = $p['region'];
        }
        foreach ($p['variants'] as $i => $v) {
            $out[self::VARIANT_TAG . $i] = $v;
        }
        foreach ($p['private'] as $i => $v) {
            $out[self::PRIVATE_TAG . $i] = $v;
        }
        return $out;
    }

    public static function getAllVariants(string $locale): ?array
    {
        return __Intl::parse(self::arg($locale))['variants'];
    }

    public static function canonicalize(string $locale): ?string
    {
        return __Intl::canonicalize(self::arg($locale));
    }

    public static function filterMatches(string $languageTag, string $locale, bool $canonicalize = false): ?bool
    {
        $locale = self::arg($locale);
        $tag = strtolower(str_replace('-', '_', $canonicalize ? __Intl::canonicalize($languageTag) : $languageTag));
        $loc = strtolower(str_replace('-', '_', $canonicalize ? __Intl::canonicalize($locale) : $locale));
        if ($loc === '*' || $loc === 'root' || $loc === '') {
            return true;
        }
        // the range ($locale) matches the tag when it equals the tag or a prefix of it ending at a subtag boundary
        $tag = preg_replace('/@.*$/', '', $tag);
        $loc = preg_replace('/@.*$/', '', $loc);
        while (true) {
            if ($tag === $loc) {
                return true;
            }
            $cut = strrpos($tag, '_');
            if ($cut === false) {
                return false;
            }
            $tag = substr($tag, 0, $cut);
            // a single-letter subtag before the cut is dropped too
            if (strlen($tag) > 2 && $tag[strlen($tag) - 2] === '_') {
                $tag = substr($tag, 0, -2);
            }
        }
    }

    public static function lookup(array $languageTag, string $locale, bool $canonicalize = false, ?string $defaultLocale = null): ?string
    {
        $locale = self::arg($locale);
        $norm = fn (string $s): string => strtolower(str_replace('-', '_', $canonicalize ? __Intl::canonicalize($s) : $s));
        $tags = [];
        foreach ($languageTag as $t) {
            $tags[$norm((string)$t)] = $canonicalize ? __Intl::canonicalize((string)$t) : (string)$t;
        }
        $want = $norm($locale);
        $want = preg_replace('/@.*$/', '', $want);
        while ($want !== '') {
            if (isset($tags[$want])) {
                return $tags[$want];
            }
            $cut = strrpos($want, '_');
            if ($cut === false) {
                break;
            }
            $want = substr($want, 0, $cut);
            if (strlen($want) > 2 && $want[strlen($want) - 2] === '_') {
                $want = substr($want, 0, -2);
            }
        }
        return $defaultLocale ?? '';
    }

    public static function acceptFromHttp(string $header): string|false
    {
        $best = null;
        $bestQ = -1.0;
        foreach (explode(',', $header) as $i => $part) {
            $part = trim($part);
            if ($part === '') {
                continue;
            }
            $q = 1.0;
            $bits = explode(';', $part);
            $tag = trim($bits[0]);
            for ($k = 1; $k < count($bits); $k++) {
                if (preg_match('/^\s*q\s*=\s*([0-9.]+)\s*$/', $bits[$k], $m)) {
                    $q = (float)$m[1];
                }
            }
            if ($tag === '*' || $q <= 0) {
                continue;
            }
            if ($q > $bestQ) {
                $bestQ = $q;
                $best = $tag;
            }
        }
        if ($best === null) {
            return false;
        }
        // the best language that ICU has data for (here: the languages with display names)
        $c = __Intl::canonicalize($best);
        $p = __Intl::parse($c);
        $known = __IntlData::of('en')['names']['lang'];
        if (!isset($known[$p['language']])) {
            return false;
        }
        return $c;
    }

    public static function isRightToLeft(string $locale): bool
    {
        $p = __Intl::parse(self::arg($locale));
        if (in_array($p['script'], ['Arab', 'Hebr', 'Thaa', 'Syrc', 'Nkoo', 'Adlm', 'Rohg'], true)) {
            return true;
        }
        if ($p['script'] !== '') {
            return false;
        }
        return in_array($p['language'], ['ar', 'he', 'fa', 'ur', 'ps', 'sd', 'ug', 'yi', 'dv', 'ckb', 'ks', 'syr', 'iw'], true);
    }
}

function locale_get_default(): string
{
    return Locale::getDefault();
}

function locale_set_default(string $locale): bool
{
    return Locale::setDefault($locale);
}

function locale_get_primary_language(string $locale): ?string
{
    return Locale::getPrimaryLanguage($locale);
}

function locale_get_script(string $locale): ?string
{
    return Locale::getScript($locale);
}

function locale_get_region(string $locale): ?string
{
    return Locale::getRegion($locale);
}

function locale_get_keywords(string $locale): array|false|null
{
    return Locale::getKeywords($locale);
}

function locale_get_display_script(string $locale, ?string $displayLocale = null): string|false
{
    return Locale::getDisplayScript($locale, $displayLocale);
}

function locale_get_display_region(string $locale, ?string $displayLocale = null): string|false
{
    return Locale::getDisplayRegion($locale, $displayLocale);
}

function locale_get_display_name(string $locale, ?string $displayLocale = null): string|false
{
    return Locale::getDisplayName($locale, $displayLocale);
}

function locale_get_display_language(string $locale, ?string $displayLocale = null): string|false
{
    return Locale::getDisplayLanguage($locale, $displayLocale);
}

function locale_get_display_variant(string $locale, ?string $displayLocale = null): string|false
{
    return Locale::getDisplayVariant($locale, $displayLocale);
}

function locale_compose(array $subtags): string|false
{
    return Locale::composeLocale($subtags);
}

function locale_parse(string $locale): ?array
{
    return Locale::parseLocale($locale);
}

function locale_get_all_variants(string $locale): ?array
{
    return Locale::getAllVariants($locale);
}

function locale_filter_matches(string $languageTag, string $locale, bool $canonicalize = false): ?bool
{
    return Locale::filterMatches($languageTag, $locale, $canonicalize);
}

function locale_canonicalize(string $locale): ?string
{
    return Locale::canonicalize($locale);
}

function locale_lookup(array $languageTag, string $locale, bool $canonicalize = false, ?string $defaultLocale = null): ?string
{
    return Locale::lookup($languageTag, $locale, $canonicalize, $defaultLocale);
}

function locale_accept_from_http(string $header): string|false
{
    return Locale::acceptFromHttp($header);
}

/** PHP 8.5 */
function locale_is_right_to_left(string $locale): bool
{
    return Locale::isRightToLeft($locale);
}
