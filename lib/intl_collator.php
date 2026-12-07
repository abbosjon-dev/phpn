<?php
// phpn: Collator without ICU (docs/language/intl.md). The sort keys are built in C (runtime/mod_intl_coll.c) from
// the collation elements of runtime/intl/coll.h; comparing two strings compares their keys.

class Collator
{
    public const DEFAULT_VALUE = -1;
    public const PRIMARY = 0;
    public const SECONDARY = 1;
    public const TERTIARY = 2;
    public const DEFAULT_STRENGTH = 2;
    public const QUATERNARY = 3;
    public const IDENTICAL = 15;
    public const OFF = 16;
    public const ON = 17;
    public const SHIFTED = 20;
    public const NON_IGNORABLE = 21;
    public const LOWER_FIRST = 24;
    public const UPPER_FIRST = 25;
    public const FRENCH_COLLATION = 0;
    public const ALTERNATE_HANDLING = 1;
    public const CASE_FIRST = 2;
    public const CASE_LEVEL = 3;
    public const NORMALIZATION_MODE = 4;
    public const STRENGTH = 5;
    public const HIRAGANA_QUATERNARY_MODE = 6;
    public const NUMERIC_COLLATION = 7;
    public const SORT_REGULAR = 0;
    public const SORT_STRING = 1;
    public const SORT_NUMERIC = 2;

    /** languages with a stored tailoring (the rest use the root collation) */
    private const TAILORED = ['ru', 'uz', 'tr', 'es', 'ar', 'ja', 'zh', 'ko'];
    /** the collation locales of ICU (the VALID locale is the longest one that the requested id starts with) */
    private const VALID = [
        'af', 'am', 'ar', 'ar_SA', 'as', 'az', 'be', 'bg', 'bn', 'bo', 'br', 'bs', 'bs_Cyrl', 'ca', 'ceb', 'chr',
        'cs', 'cy', 'da', 'de', 'de_AT', 'dsb', 'dz', 'ee', 'el', 'en', 'en_US', 'en_US_POSIX', 'eo', 'es', 'et',
        'fa', 'fa_AF', 'ff', 'ff_Adlm', 'fi', 'fil', 'fo', 'fr', 'fr_CA', 'fy', 'ga', 'gl', 'gu', 'ha', 'haw', 'he',
        'he_IL', 'hi', 'hr', 'hsb', 'hu', 'hy', 'id', 'id_ID', 'ig', 'is', 'it', 'ja', 'ka', 'kk', 'kl', 'km', 'kn',
        'ko', 'kok', 'ku', 'ky', 'lb', 'lij', 'lkt', 'ln', 'lo', 'lt', 'lv', 'mk', 'ml', 'mn', 'mr', 'ms', 'mt',
        'my', 'nb', 'nb_NO', 'ne', 'nl', 'nn', 'no', 'om', 'or', 'pa', 'pa_Guru', 'pa_Guru_IN', 'pl', 'ps', 'pt',
        'ro', 'ru', 'sa', 'se', 'si', 'sk', 'sl', 'smn', 'sq', 'sr', 'sr_Cyrl', 'sr_Cyrl_BA', 'sr_Cyrl_ME',
        'sr_Cyrl_RS', 'sr_Latn', 'sr_Latn_BA', 'sr_Latn_RS', 'sv', 'sw', 'ta', 'te', 'th', 'tk', 'to', 'tr', 'ug',
        'uk', 'ur', 'uz', 'vi', 'wae', 'wo', 'xh', 'yi', 'yo', 'zh', 'zh_Hans', 'zh_Hans_CN', 'zh_Hans_SG',
        'zh_Hant', 'zh_Hant_HK', 'zh_Hant_MO', 'zh_Hant_TW', 'zu'];

    private int $tailoring = -1;
    private string $actual = 'root';
    private string $valid = 'root';
    private array $attr = [];
    private array $defaults = [];
    private int $errCode = 0;
    private string $errMsg = 'U_ZERO_ERROR';

    public function __construct(string $locale)
    {
        __Intl::ok();
        $id = $locale === '' ? __Intl::defaultLocale() : $locale;
        $p = __Intl::parse($id);
        $lang = __Intl::LANG_ALIAS[strtolower($p['language'])] ?? strtolower($p['language']);
        $kw = $p['keywords'];
        $co = strtolower((string)($kw['collation'] ?? ''));
        $region = strtoupper($p['region']);
        $script = $p['script'] === '' ? '' : ucfirst(strtolower($p['script']));
        if ($lang === 'zh' && $script === '' && $region !== '') {
            $script = in_array($region, ['TW', 'HK', 'MO'], true) ? 'Hant' : 'Hans';
        }
        // VALID: the longest available prefix of language_script_region
        $cands = array_filter([$lang . ($script !== '' ? "_$script" : '') . ($region !== '' ? "_$region" : ''),
            $lang . ($region !== '' ? "_$region" : '') . ($p['variants'] ? '_' . strtoupper(implode('_', $p['variants'])) : ''),
            $lang . ($script !== '' ? "_$script" : ''), $lang]);
        $this->valid = 'root';
        foreach ($cands as $cand) {
            if (in_array($cand, self::VALID, true)) {
                $this->valid = $cand;
                break;
            }
        }
        if ($lang === 'en' && $region === 'US' && in_array('POSIX', array_map('strtoupper', $p['variants']), true)) {
            $this->valid = 'en_US_POSIX';
        }
        // ACTUAL: the tailoring used
        $name = null;
        if ($this->valid === 'en_US_POSIX') {
            $name = 'en_US_POSIX';
        } elseif ($lang === 'de' && $co === 'phonebook') {
            $name = 'de@collation=phonebook';
        } elseif ($lang === 'es' && $co === 'traditional') {
            $name = 'es@collation=traditional';
        } elseif (in_array($lang, self::TAILORED, true)) {
            $name = $lang;
        }
        if ($co !== '' && $name !== null && str_contains($name, '@')) {
            $this->valid = $name;
        }
        $this->tailoring = $name === null ? -1 : __coll_tailoring($name);
        $this->actual = $name ?? ($this->valid === 'fr_CA' ? 'fr_CA' : 'root');
        if ($lang === 'zh' && $script === 'Hant') {
            $this->actual = 'zh@collation=stroke';
        }
        $this->defaults = [self::FRENCH_COLLATION => $this->valid === 'fr_CA' ? self::ON : self::OFF,
            self::ALTERNATE_HANDLING => self::NON_IGNORABLE, self::CASE_FIRST => self::OFF, self::CASE_LEVEL => self::OFF,
            self::NORMALIZATION_MODE => self::OFF, self::STRENGTH => self::TERTIARY, self::HIRAGANA_QUATERNARY_MODE => self::OFF,
            self::NUMERIC_COLLATION => self::OFF];
        $this->attr = $this->defaults;
        // -u- keywords: colnumeric, colstrength, colcasefirst, colalternate
        if (($kw['colnumeric'] ?? '') === 'yes') {
            $this->attr[self::NUMERIC_COLLATION] = self::ON;
        }
        $st = ['primary' => 0, 'secondary' => 1, 'tertiary' => 2, 'quaternary' => 3, 'identical' => 15][strtolower((string)($kw['colstrength'] ?? ''))] ?? null;
        if ($st !== null) {
            $this->attr[self::STRENGTH] = $st;
        }
        $cf = ['upper' => self::UPPER_FIRST, 'lower' => self::LOWER_FIRST][strtolower((string)($kw['colcasefirst'] ?? ''))] ?? null;
        if ($cf !== null) {
            $this->attr[self::CASE_FIRST] = $cf;
        }
        if (strtolower((string)($kw['colalternate'] ?? '')) === 'shifted') {
            $this->attr[self::ALTERNATE_HANDLING] = self::SHIFTED;
        }
    }

    public static function create(string $locale): ?Collator
    {
        return new Collator($locale);
    }

    private function fail(int $code, string $msg): void
    {
        $this->errCode = $code;
        $this->errMsg = $msg . ': ' . intl_error_name($code);
        __Intl::error($code, $msg);
    }

    private function clear(): void
    {
        $this->errCode = 0;
        $this->errMsg = 'U_ZERO_ERROR';
        __Intl::ok();
    }

    private function options(): int
    {
        $a = $this->attr;
        return $a[self::STRENGTH] | ($a[self::CASE_FIRST] === self::LOWER_FIRST ? 16 : ($a[self::CASE_FIRST] === self::UPPER_FIRST ? 32 : 0))
            | ($a[self::NUMERIC_COLLATION] === self::ON ? 64 : 0) | ($a[self::ALTERNATE_HANDLING] === self::SHIFTED ? 128 : 0)
            | ($a[self::FRENCH_COLLATION] === self::ON ? 256 : 0);
    }

    /** @internal the sort key of a string (null: not UTF-8) */
    public function key(string $s): ?string
    {
        $nfd = __uni_norm($s, $this->attr[self::NORMALIZATION_MODE] === self::ON ? 0 : 6);
        if ($nfd === null) {
            return null;
        }
        $k = __coll_key($nfd, $this->tailoring, $this->options());
        if ($this->attr[self::STRENGTH] === self::IDENTICAL && $this->attr[self::NORMALIZATION_MODE] !== self::ON) {
            // the identical level is the NFD of the input (with canonical reordering); BOCSU bytes are never 01
            $full = __uni_norm($s, 0);
            if ($full !== $nfd) {
                $f = __coll_key($full, $this->tailoring, $this->options());
                $k = substr($k, 0, strrpos($k, "\x01") + 1) . substr($f, strrpos($f, "\x01") + 1);
            }
        }
        return $k;
    }

    public function compare(string $string1, string $string2): int|false
    {
        $this->clear();
        $a = $this->key($string1);
        if ($a === null) {
            $this->fail(10, 'Error converting first argument to UTF-16');
            return false;
        }
        $b = $this->key($string2);
        if ($b === null) {
            $this->fail(10, 'Error converting second argument to UTF-16');
            return false;
        }
        return $a <=> $b;
    }

    public function getSortKey(string $string): string|false
    {
        $this->clear();
        $k = $this->key($string);
        if ($k === null) {
            $this->fail(10, 'Error converting first argument to UTF-16');
            return false;
        }
        return $k;
    }

    /** @internal the comparison of sort() / asort() */
    public function sorter(int $flags): Closure
    {
        $this->clear();
        $cache = [];
        $key = function (string $s) use (&$cache): string {
            return $cache[$s] ??= ($this->key($s) ?? $s);
        };
        if ($flags === self::SORT_NUMERIC) {
            return fn ($a, $b) => (float)$a <=> (float)$b;
        }
        if ($flags === self::SORT_STRING) {
            return fn ($a, $b) => $key((string)$a) <=> $key((string)$b);
        }
        return function ($a, $b) use ($key): int {
            if (is_string($a) && is_string($b) && !(is_numeric($a) && is_numeric($b))) {
                return $key($a) <=> $key($b);
            }
            $na = is_string($a) && is_numeric($a) ? $a + 0 : $a;
            $nb = is_string($b) && is_numeric($b) ? $b + 0 : $b;
            if (is_string($na) && is_string($nb)) {
                return $key($na) <=> $key($nb);
            }
            return $na <=> $nb;
        };
    }

    public function sort(array &$array, int $flags = self::SORT_REGULAR): bool
    {
        $vals = array_values($array);
        self::zsort($vals, $this->sorter($flags));
        $array = $vals;
        return true;
    }

    public function asort(array &$array, int $flags = self::SORT_REGULAR): bool
    {
        $cmp = $this->sorter($flags);
        $pairs = [];
        foreach ($array as $k => $v) {
            $pairs[] = [$k, $v];
        }
        self::zsort($pairs, fn ($x, $y) => $cmp($x[1], $y[1]));
        $array = [];
        foreach ($pairs as [$k, $v]) {
            $array[$k] = $v;
        }
        return true;
    }

    /**
     * @internal PHP's zend_sort (Zend/zend_sort.c: insertion sort up to 16 elements, else a quicksort), which
     * Collator's sorts use: elements that compare equal end up in the order it leaves them (it is not stable)
     */
    public static function zsort(array &$a, Closure $cmp, int $lo = 0, ?int $n = null): void
    {
        $n ??= count($a);
        while (true) {
            if ($n <= 16) {
                self::zinsert($a, $cmp, $lo, $n);
                return;
            }
            $start = $lo;
            $end = $lo + $n;
            $offset = $n >> 1;
            $pivot = $start + $offset;
            if ($n >> 10) {
                $delta = $offset >> 1;
                self::z5($a, $cmp, $start, $start + $delta, $pivot, $pivot + $delta, $end - 1);
            } else {
                self::z3($a, $cmp, $start, $pivot, $end - 1);
            }
            [$a[$start + 1], $a[$pivot]] = [$a[$pivot], $a[$start + 1]];
            $pivot = $start + 1;
            $i = $pivot + 1;
            $j = $end - 1;
            while (true) {
                while ($cmp($a[$pivot], $a[$i]) > 0) {
                    $i++;
                    if ($i === $j) {
                        break 2;
                    }
                }
                $j--;
                if ($j === $i) {
                    break;
                }
                while ($cmp($a[$j], $a[$pivot]) > 0) {
                    $j--;
                    if ($j === $i) {
                        break 2;
                    }
                }
                [$a[$i], $a[$j]] = [$a[$j], $a[$i]];
                $i++;
                if ($i === $j) {
                    break;
                }
            }
            [$a[$pivot], $a[$i - 1]] = [$a[$i - 1], $a[$pivot]];
            if (($i - 1) - $start < $end - $i) {
                self::zsort($a, $cmp, $start, $i - $start - 1);
                $lo = $i;
                $n = $end - $i;
            } else {
                self::zsort($a, $cmp, $i, $end - $i);
                $lo = $start;
                $n = $i - $start - 1;
            }
        }
    }

    private static function z2(array &$a, Closure $cmp, int $x, int $y): void
    {
        if ($cmp($a[$x], $a[$y]) > 0) {
            [$a[$x], $a[$y]] = [$a[$y], $a[$x]];
        }
    }

    private static function z3(array &$a, Closure $cmp, int $x, int $y, int $z): void
    {
        if (!($cmp($a[$x], $a[$y]) > 0)) {
            if (!($cmp($a[$y], $a[$z]) > 0)) {
                return;
            }
            [$a[$y], $a[$z]] = [$a[$z], $a[$y]];
            self::z2($a, $cmp, $x, $y);
            return;
        }
        if (!($cmp($a[$z], $a[$y]) > 0)) {
            [$a[$x], $a[$z]] = [$a[$z], $a[$x]];
            return;
        }
        [$a[$x], $a[$y]] = [$a[$y], $a[$x]];
        self::z2($a, $cmp, $y, $z);
    }

    private static function z4(array &$a, Closure $cmp, int $x, int $y, int $z, int $w): void
    {
        self::z3($a, $cmp, $x, $y, $z);
        if ($cmp($a[$z], $a[$w]) > 0) {
            [$a[$z], $a[$w]] = [$a[$w], $a[$z]];
            if ($cmp($a[$y], $a[$z]) > 0) {
                [$a[$y], $a[$z]] = [$a[$z], $a[$y]];
                self::z2($a, $cmp, $x, $y);
            }
        }
    }

    private static function z5(array &$a, Closure $cmp, int $x, int $y, int $z, int $w, int $v): void
    {
        self::z4($a, $cmp, $x, $y, $z, $w);
        if ($cmp($a[$w], $a[$v]) > 0) {
            [$a[$w], $a[$v]] = [$a[$v], $a[$w]];
            if ($cmp($a[$z], $a[$w]) > 0) {
                [$a[$z], $a[$w]] = [$a[$w], $a[$z]];
                if ($cmp($a[$y], $a[$z]) > 0) {
                    [$a[$y], $a[$z]] = [$a[$z], $a[$y]];
                    self::z2($a, $cmp, $x, $y);
                }
            }
        }
    }

    private static function zinsert(array &$a, Closure $cmp, int $s, int $n): void
    {
        switch ($n) {
            case 0:
            case 1:
                return;
            case 2:
                self::z2($a, $cmp, $s, $s + 1);
                return;
            case 3:
                self::z3($a, $cmp, $s, $s + 1, $s + 2);
                return;
            case 4:
                self::z4($a, $cmp, $s, $s + 1, $s + 2, $s + 3);
                return;
            case 5:
                self::z5($a, $cmp, $s, $s + 1, $s + 2, $s + 3, $s + 4);
                return;
        }
        $end = $s + $n;
        $sentry = $s + 6;
        for ($i = $s + 1; $i < $sentry; $i++) {
            $j = $i - 1;
            if (!($cmp($a[$j], $a[$i]) > 0)) {
                continue;
            }
            while ($j !== $s) {
                $j--;
                if (!($cmp($a[$j], $a[$i]) > 0)) {
                    $j++;
                    break;
                }
            }
            self::zmove($a, $i, $j);
        }
        for ($i = $sentry; $i < $end; $i++) {
            $j = $i - 1;
            if (!($cmp($a[$j], $a[$i]) > 0)) {
                continue;
            }
            while (true) {
                $j -= 2;
                if (!($cmp($a[$j], $a[$i]) > 0)) {
                    $j++;
                    if (!($cmp($a[$j], $a[$i]) > 0)) {
                        $j++;
                    }
                    break;
                }
                if ($j === $s) {
                    break;
                }
                if ($j === $s + 1) {
                    $j--;
                    if ($cmp($a[$i], $a[$j]) > 0) {
                        $j++;
                    }
                    break;
                }
            }
            self::zmove($a, $i, $j);
        }
    }

    /** moves element $i down to $j (the swaps of zend_insert_sort) */
    private static function zmove(array &$a, int $i, int $j): void
    {
        $x = $a[$i];
        for ($k = $i; $k > $j; $k--) {
            $a[$k] = $a[$k - 1];
        }
        $a[$j] = $x;
    }

    public function sortWithSortKeys(array &$array): bool
    {
        $this->clear();
        $keys = [];
        foreach ($array as $i => $v) {
            $keys[$i] = $this->key((string)$v) ?? (string)$v;
        }
        $vals = array_values($array);
        $order = array_keys($vals);
        $kv = array_values($keys);
        self::zsort($order, fn ($x, $y) => strcmp($kv[$x], $kv[$y]));
        $array = [];
        foreach ($order as $i) {
            $array[] = $vals[$i];
        }
        return true;
    }

    public function getAttribute(int $attribute): int|false
    {
        $this->clear();
        if (!isset($this->attr[$attribute])) {
            $this->fail(1, 'Error getting attribute value');
            return false;
        }
        return $this->attr[$attribute];
    }

    public function setAttribute(int $attribute, int $value): bool
    {
        $this->clear();
        if (!isset($this->attr[$attribute])) {
            $this->fail(1, 'Error setting attribute value');
            return false;
        }
        if ($value === self::DEFAULT_VALUE) {
            $this->attr[$attribute] = $this->defaults[$attribute];
            return true;
        }
        $ok = match ($attribute) {
            self::STRENGTH => in_array($value, [0, 1, 2, 3, 15], true),
            self::ALTERNATE_HANDLING => $value === self::SHIFTED || $value === self::NON_IGNORABLE,
            self::CASE_FIRST => in_array($value, [self::OFF, self::LOWER_FIRST, self::UPPER_FIRST], true),
            default => $value === self::ON || $value === self::OFF,
        };
        if (!$ok) {
            $this->fail(1, 'Error setting attribute value');
            return false;
        }
        $this->attr[$attribute] = $value;
        return true;
    }

    public function getStrength(): int
    {
        return $this->attr[self::STRENGTH];
    }

    public function setStrength(int $strength): bool
    {
        if (in_array($strength, [0, 1, 2, 3, 15], true)) {
            $this->attr[self::STRENGTH] = $strength;
        } elseif ($strength === self::DEFAULT_VALUE) {
            $this->attr[self::STRENGTH] = $this->defaults[self::STRENGTH];
        }
        return true;
    }

    public function getLocale(int $type): string|false
    {
        $this->clear();
        if ($type === 0) {
            return $this->actual;
        }
        if ($type === 1) {
            return $this->valid;
        }
        $this->fail(1, 'Error getting locale by type');
        return false;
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

function collator_create(string $locale): ?Collator
{
    return Collator::create($locale);
}

function collator_compare(Collator $object, string $string1, string $string2): int|false
{
    return $object->compare($string1, $string2);
}

function collator_get_attribute(Collator $object, int $attribute): int|false
{
    return $object->getAttribute($attribute);
}

function collator_set_attribute(Collator $object, int $attribute, int $value): bool
{
    return $object->setAttribute($attribute, $value);
}

function collator_get_strength(Collator $object): int
{
    return $object->getStrength();
}

function collator_set_strength(Collator $object, int $strength): bool
{
    return $object->setStrength($strength);
}

function collator_sort(Collator $object, array &$array, int $flags = Collator::SORT_REGULAR): bool
{
    return $object->sort($array, $flags);
}

function collator_sort_with_sort_keys(Collator $object, array &$array): bool
{
    return $object->sortWithSortKeys($array);
}

function collator_asort(Collator $object, array &$array, int $flags = Collator::SORT_REGULAR): bool
{
    return $object->asort($array, $flags);
}

function collator_get_locale(Collator $object, int $type): string|false
{
    return $object->getLocale($type);
}

function collator_get_error_code(Collator $object): int|false
{
    return $object->getErrorCode();
}

function collator_get_error_message(Collator $object): string|false
{
    return $object->getErrorMessage();
}

function collator_get_sort_key(Collator $object, string $string): string|false
{
    return $object->getSortKey($string);
}
