<?php
// phpn: the shared part of PHP's intl extension (docs/language/intl.md): constants, IntlException, the global
// error (intl_get_error_code ...), the default locale and locale id parsing. Linked with any intl class.

// constants of ext/intl (PHP 8.3)
const INTL_MAX_LOCALE_LEN = 156;
const GRAPHEME_EXTR_COUNT = 0;
const GRAPHEME_EXTR_MAXBYTES = 1;
const GRAPHEME_EXTR_MAXCHARS = 2;
const IDNA_DEFAULT = 0;
const IDNA_ALLOW_UNASSIGNED = 1;
const IDNA_USE_STD3_RULES = 2;
const IDNA_CHECK_BIDI = 4;
const IDNA_CHECK_CONTEXTJ = 8;
const IDNA_NONTRANSITIONAL_TO_ASCII = 16;
const IDNA_NONTRANSITIONAL_TO_UNICODE = 32;
const INTL_IDNA_VARIANT_UTS46 = 1;
const IDNA_ERROR_EMPTY_LABEL = 1;
const IDNA_ERROR_LABEL_TOO_LONG = 2;
const IDNA_ERROR_DOMAIN_NAME_TOO_LONG = 4;
const IDNA_ERROR_LEADING_HYPHEN = 8;
const IDNA_ERROR_TRAILING_HYPHEN = 16;
const IDNA_ERROR_HYPHEN_3_4 = 32;
const IDNA_ERROR_LEADING_COMBINING_MARK = 64;
const IDNA_ERROR_DISALLOWED = 128;
const IDNA_ERROR_PUNYCODE = 256;
const IDNA_ERROR_LABEL_HAS_DOT = 512;
const IDNA_ERROR_INVALID_ACE_LABEL = 1024;
const IDNA_ERROR_BIDI = 2048;
const IDNA_ERROR_CONTEXTJ = 4096;
const ULOC_ACTUAL_LOCALE = 0;
const ULOC_VALID_LOCALE = 1;
const U_USING_FALLBACK_WARNING = -128;
const U_ERROR_WARNING_START = -128;
const U_USING_DEFAULT_WARNING = -127;
const U_SAFECLONE_ALLOCATED_WARNING = -126;
const U_STATE_OLD_WARNING = -125;
const U_STRING_NOT_TERMINATED_WARNING = -124;
const U_SORT_KEY_TOO_SHORT_WARNING = -123;
const U_AMBIGUOUS_ALIAS_WARNING = -122;
const U_DIFFERENT_UCA_VERSION = -121;
const U_ERROR_WARNING_LIMIT = -119;
const U_ZERO_ERROR = 0;
const U_ILLEGAL_ARGUMENT_ERROR = 1;
const U_MISSING_RESOURCE_ERROR = 2;
const U_INVALID_FORMAT_ERROR = 3;
const U_FILE_ACCESS_ERROR = 4;
const U_INTERNAL_PROGRAM_ERROR = 5;
const U_MESSAGE_PARSE_ERROR = 6;
const U_MEMORY_ALLOCATION_ERROR = 7;
const U_INDEX_OUTOFBOUNDS_ERROR = 8;
const U_PARSE_ERROR = 9;
const U_INVALID_CHAR_FOUND = 10;
const U_TRUNCATED_CHAR_FOUND = 11;
const U_ILLEGAL_CHAR_FOUND = 12;
const U_INVALID_TABLE_FORMAT = 13;
const U_INVALID_TABLE_FILE = 14;
const U_BUFFER_OVERFLOW_ERROR = 15;
const U_UNSUPPORTED_ERROR = 16;
const U_RESOURCE_TYPE_MISMATCH = 17;
const U_ILLEGAL_ESCAPE_SEQUENCE = 18;
const U_UNSUPPORTED_ESCAPE_SEQUENCE = 19;
const U_NO_SPACE_AVAILABLE = 20;
const U_CE_NOT_FOUND_ERROR = 21;
const U_PRIMARY_TOO_LONG_ERROR = 22;
const U_STATE_TOO_OLD_ERROR = 23;
const U_TOO_MANY_ALIASES_ERROR = 24;
const U_ENUM_OUT_OF_SYNC_ERROR = 25;
const U_INVARIANT_CONVERSION_ERROR = 26;
const U_INVALID_STATE_ERROR = 27;
const U_COLLATOR_VERSION_MISMATCH = 28;
const U_USELESS_COLLATOR_ERROR = 29;
const U_NO_WRITE_PERMISSION = 30;
const U_STANDARD_ERROR_LIMIT = 32;
const U_BAD_VARIABLE_DEFINITION = 65536;
const U_PARSE_ERROR_START = 65536;
const U_MALFORMED_RULE = 65537;
const U_MALFORMED_SET = 65538;
const U_MALFORMED_SYMBOL_REFERENCE = 65539;
const U_MALFORMED_UNICODE_ESCAPE = 65540;
const U_MALFORMED_VARIABLE_DEFINITION = 65541;
const U_MALFORMED_VARIABLE_REFERENCE = 65542;
const U_MISMATCHED_SEGMENT_DELIMITERS = 65543;
const U_MISPLACED_ANCHOR_START = 65544;
const U_MISPLACED_CURSOR_OFFSET = 65545;
const U_MISPLACED_QUANTIFIER = 65546;
const U_MISSING_OPERATOR = 65547;
const U_MISSING_SEGMENT_CLOSE = 65548;
const U_MULTIPLE_ANTE_CONTEXTS = 65549;
const U_MULTIPLE_CURSORS = 65550;
const U_MULTIPLE_POST_CONTEXTS = 65551;
const U_TRAILING_BACKSLASH = 65552;
const U_UNDEFINED_SEGMENT_REFERENCE = 65553;
const U_UNDEFINED_VARIABLE = 65554;
const U_UNQUOTED_SPECIAL = 65555;
const U_UNTERMINATED_QUOTE = 65556;
const U_RULE_MASK_ERROR = 65557;
const U_MISPLACED_COMPOUND_FILTER = 65558;
const U_MULTIPLE_COMPOUND_FILTERS = 65559;
const U_INVALID_RBT_SYNTAX = 65560;
const U_INVALID_PROPERTY_PATTERN = 65561;
const U_MALFORMED_PRAGMA = 65562;
const U_UNCLOSED_SEGMENT = 65563;
const U_ILLEGAL_CHAR_IN_SEGMENT = 65564;
const U_VARIABLE_RANGE_EXHAUSTED = 65565;
const U_VARIABLE_RANGE_OVERLAP = 65566;
const U_ILLEGAL_CHARACTER = 65567;
const U_INTERNAL_TRANSLITERATOR_ERROR = 65568;
const U_INVALID_ID = 65569;
const U_INVALID_FUNCTION = 65570;
const U_PARSE_ERROR_LIMIT = 65571;
const U_UNEXPECTED_TOKEN = 65792;
const U_FMT_PARSE_ERROR_START = 65792;
const U_MULTIPLE_DECIMAL_SEPARATORS = 65793;
const U_MULTIPLE_DECIMAL_SEPERATORS = 65793;
const U_MULTIPLE_EXPONENTIAL_SYMBOLS = 65794;
const U_MALFORMED_EXPONENTIAL_PATTERN = 65795;
const U_MULTIPLE_PERCENT_SYMBOLS = 65796;
const U_MULTIPLE_PERMILL_SYMBOLS = 65797;
const U_MULTIPLE_PAD_SPECIFIERS = 65798;
const U_PATTERN_SYNTAX_ERROR = 65799;
const U_ILLEGAL_PAD_POSITION = 65800;
const U_UNMATCHED_BRACES = 65801;
const U_UNSUPPORTED_PROPERTY = 65802;
const U_UNSUPPORTED_ATTRIBUTE = 65803;
const U_FMT_PARSE_ERROR_LIMIT = 65812;
const U_BRK_INTERNAL_ERROR = 66048;
const U_BRK_ERROR_START = 66048;
const U_BRK_HEX_DIGITS_EXPECTED = 66049;
const U_BRK_SEMICOLON_EXPECTED = 66050;
const U_BRK_RULE_SYNTAX = 66051;
const U_BRK_UNCLOSED_SET = 66052;
const U_BRK_ASSIGN_ERROR = 66053;
const U_BRK_VARIABLE_REDFINITION = 66054;
const U_BRK_MISMATCHED_PAREN = 66055;
const U_BRK_NEW_LINE_IN_QUOTED_STRING = 66056;
const U_BRK_UNDEFINED_VARIABLE = 66057;
const U_BRK_INIT_ERROR = 66058;
const U_BRK_RULE_EMPTY_SET = 66059;
const U_BRK_UNRECOGNIZED_OPTION = 66060;
const U_BRK_MALFORMED_RULE_TAG = 66061;
const U_BRK_ERROR_LIMIT = 66062;
const U_REGEX_INTERNAL_ERROR = 66304;
const U_REGEX_ERROR_START = 66304;
const U_REGEX_RULE_SYNTAX = 66305;
const U_REGEX_INVALID_STATE = 66306;
const U_REGEX_BAD_ESCAPE_SEQUENCE = 66307;
const U_REGEX_PROPERTY_SYNTAX = 66308;
const U_REGEX_UNIMPLEMENTED = 66309;
const U_REGEX_MISMATCHED_PAREN = 66310;
const U_REGEX_NUMBER_TOO_BIG = 66311;
const U_REGEX_BAD_INTERVAL = 66312;
const U_REGEX_MAX_LT_MIN = 66313;
const U_REGEX_INVALID_BACK_REF = 66314;
const U_REGEX_INVALID_FLAG = 66315;
const U_REGEX_LOOK_BEHIND_LIMIT = 66316;
const U_REGEX_SET_CONTAINS_STRING = 66317;
const U_REGEX_ERROR_LIMIT = 66326;
const U_IDNA_PROHIBITED_ERROR = 66560;
const U_IDNA_ERROR_START = 66560;
const U_IDNA_UNASSIGNED_ERROR = 66561;
const U_IDNA_CHECK_BIDI_ERROR = 66562;
const U_IDNA_STD3_ASCII_RULES_ERROR = 66563;
const U_IDNA_ACE_PREFIX_ERROR = 66564;
const U_IDNA_VERIFICATION_ERROR = 66565;
const U_IDNA_LABEL_TOO_LONG_ERROR = 66566;
const U_IDNA_ZERO_LENGTH_LABEL_ERROR = 66567;
const U_IDNA_DOMAIN_NAME_TOO_LONG_ERROR = 66568;
const U_IDNA_ERROR_LIMIT = 66569;
const U_STRINGPREP_PROHIBITED_ERROR = 66560;
const U_STRINGPREP_UNASSIGNED_ERROR = 66561;
const U_STRINGPREP_CHECK_BIDI_ERROR = 66562;
const U_ERROR_LIMIT = 66818;

/** the data version the tables were generated from (tools/gen-intl.php) */
const INTL_ICU_VERSION = '74.2';
const INTL_ICU_DATA_VERSION = '74.2';

class IntlException extends Exception
{
}

/** shared state of the intl classes: the last error, the default locale, locale id parsing */
final class __Intl
{
    public static int $code = 0;
    public static string $msg = 'U_ZERO_ERROR';
    public static ?string $default = null;

    /** sets the global error (intl_get_error_code / intl_get_error_message) */
    public static function error(int $code, string $msg = ''): void
    {
        self::$code = $code;
        self::$msg = $code === 0 ? 'U_ZERO_ERROR' : ($msg !== '' ? $msg . ': ' . intl_error_name($code) : intl_error_name($code));
    }

    public static function ok(): void
    {
        self::$code = 0;
        self::$msg = 'U_ZERO_ERROR';
    }

    /** ICU's default locale: LC_ALL / LC_MESSAGES / LANG ("C"/"POSIX" or unset: en_US_POSIX) */
    public static function defaultLocale(): string
    {
        if (self::$default !== null) {
            return self::$default;
        }
        $ini = ini_get('intl.default_locale');
        if (is_string($ini) && $ini !== '') {
            return self::$default = self::canonicalize($ini);
        }
        $env = '';
        foreach (['LC_ALL', 'LC_MESSAGES', 'LANG'] as $k) {
            $v = getenv($k);
            if (is_string($v) && $v !== '') {
                $env = $v;
                break;
            }
        }
        $at = strpos($env, '@');
        $mod = '';
        if ($at !== false) {
            $mod = substr($env, $at + 1);
            $env = substr($env, 0, $at);
        }
        $dot = strpos($env, '.');
        if ($dot !== false) {
            $env = substr($env, 0, $dot);
        }
        if ($env === '' || $env === 'C' || $env === 'POSIX') {
            return self::$default = 'en_US_POSIX';
        }
        if ($mod === 'latin') {
            $p = explode('_', $env);
            $env = $p[0] . '_Latn' . (isset($p[1]) ? '_' . $p[1] : '');
        } elseif ($mod === 'cyrillic') {
            $p = explode('_', $env);
            $env = $p[0] . '_Cyrl' . (isset($p[1]) ? '_' . $p[1] : '');
        }
        return self::$default = self::canonicalize($env);
    }

    /**
     * parts of a locale id: ['language' => 'uz', 'script' => 'Cyrl', 'region' => 'UZ', 'variants' => [...],
     * 'keywords' => [...], 'private' => [...], 'grandfathered' => ?string]; ICU ids (uz_Cyrl_UZ@currency=UZS) and
     * BCP 47 tags (uz-Cyrl-UZ-u-cu-uzs) both work
     */
    public static function parse(string $id): array
    {
        $r = ['language' => '', 'extlang' => [], 'script' => '', 'region' => '', 'variants' => [], 'keywords' => [], 'private' => [], 'grandfathered' => null];
        $kw = '';
        $at = strpos($id, '@');
        if ($at !== false) {
            $kw = substr($id, $at + 1);
            $id = substr($id, 0, $at);
        }
        $dot = strpos($id, '.');
        if ($dot !== false) {
            $id = substr($id, 0, $dot);
        }
        $lower = strtolower(str_replace('_', '-', $id));
        if (isset(self::GRANDFATHERED[$lower])) {
            $r['grandfathered'] = $lower;
            $id = self::GRANDFATHERED[$lower];
        }
        $parts = $id === '' ? [] : preg_split('/[-_]/', $id);
        $i = 0;
        $n = count($parts);
        if ($i < $n && preg_match('/^([a-zA-Z]{2,8}|[xXiI])$/', $parts[$i])) {
            $l = strtolower($parts[$i]);
            if ($l === 'x' || $l === 'i') {
                $r['private'] = array_slice($parts, $i + 1);
                return $r;
            }
            $r['language'] = $l === 'root' ? '' : $l;
            $i++;
        }
        while ($i < $n && count($r['extlang']) < 3 && preg_match('/^[a-zA-Z]{3}$/', $parts[$i]) && $r['language'] !== '' && strlen($r['language']) <= 3
            && !self::isScriptOrRegion($parts[$i])) {
            $r['extlang'][] = strtolower($parts[$i]);
            $i++;
        }
        if ($i < $n && preg_match('/^[a-zA-Z]{4}$/', $parts[$i])) {
            $r['script'] = ucfirst(strtolower($parts[$i]));
            $i++;
        }
        if ($i < $n && preg_match('/^([a-zA-Z]{2}|[0-9]{3})$/', $parts[$i])) {
            $r['region'] = strtoupper($parts[$i]);
            $i++;
        }
        while ($i < $n) {
            $p = $parts[$i];
            if (strlen($p) === 1) {
                $single = strtolower($p);
                if ($single === 'x') {
                    $r['private'] = array_slice($parts, $i + 1);
                    break;
                }
                // BCP 47 extension: -u-cu-usd -> currency=usd
                $j = $i + 1;
                $ext = [];
                while ($j < $n && strlen($parts[$j]) > 1) {
                    $ext[] = strtolower($parts[$j]);
                    $j++;
                }
                if ($single === 'u') {
                    for ($k = 0; $k < count($ext); $k++) {
                        if (strlen($ext[$k]) === 2) {
                            $key = self::BCP_KEYS[$ext[$k]] ?? $ext[$k];
                            $val = [];
                            while ($k + 1 < count($ext) && strlen($ext[$k + 1]) > 2) {
                                $val[] = $ext[++$k];
                            }
                            $r['keywords'][$key] = self::BCP_VALUES[$key][implode('-', $val)] ?? implode('-', $val);
                        }
                    }
                }
                $i = $j;
                continue;
            }
            if ($p !== '') {
                $r['variants'][] = strtoupper($p);
            }
            $i++;
        }
        if ($kw !== '') {
            foreach (explode(';', $kw) as $pair) {
                $eq = strpos($pair, '=');
                if ($eq !== false) {
                    $r['keywords'][strtolower(trim(substr($pair, 0, $eq)))] = trim(substr($pair, $eq + 1));
                }
            }
            ksort($r['keywords']);
        }
        return $r;
    }

    private static function isScriptOrRegion(string $p): bool
    {
        return false;
    }

    /** ICU id of the parts (uz_Cyrl_UZ@currency=UZS) */
    public static function compose(array $p, bool $keywords = true): string
    {
        $s = $p['language'];
        if ($p['script'] !== '') {
            $s .= '_' . $p['script'];
        }
        if ($p['region'] !== '' || $p['variants']) {
            $s .= '_' . $p['region'];
        }
        if ($p['variants']) {
            $s .= '_' . implode('_', $p['variants']);
        }
        if ($keywords && $p['keywords']) {
            $kv = [];
            foreach ($p['keywords'] as $k => $v) {
                $kv[] = "$k=$v";
            }
            $s .= '@' . implode(';', $kv);
        }
        return $s;
    }

    public static function canonicalize(string $id): string
    {
        if ($id === '') {
            return '';
        }
        $p = self::parse($id);
        if ($p['grandfathered'] !== null && $p['language'] === '') {
            return $p['grandfathered'];
        }
        $p['language'] = self::LANG_ALIAS[$p['language']] ?? $p['language'];
        if ($p['private'] && $p['language'] === '') {
            return 'x_' . implode('_', array_map('strtolower', $p['private']));
        }
        $s = self::compose($p);
        if ($p['private']) {
            $s .= ($p['region'] === '' && !$p['variants'] ? '__' : '_') . 'X_' . implode('_', array_map('strtoupper', $p['private']));
        }
        return $s;
    }

    /** a locale id from user input with the language, script, region ... normalized and keywords dropped (data lookup) */
    public static function baseId(string $id): string
    {
        $p = self::parse($id);
        $p['language'] = self::LANG_ALIAS[$p['language']] ?? $p['language'];
        return self::compose($p, false);
    }

    /** the keywords of a locale id (currency=EUR, collation=..., numbers=...) */
    public static function keywords(string $id): array
    {
        return self::parse($id)['keywords'];
    }

    public const LANG_ALIAS = ['iw' => 'he', 'in' => 'id', 'ji' => 'yi', 'jw' => 'jv', 'mo' => 'ro', 'tl' => 'fil', 'no' => 'nb'];
    public const GRANDFATHERED = ['art-lojban' => 'jbo', 'en-gb-oed' => 'en_GB_OXENDICT', 'i-ami' => 'ami', 'i-bnn' => 'bnn',
        'i-hak' => 'hak', 'i-klingon' => 'tlh', 'i-lux' => 'lb', 'i-navajo' => 'nv', 'i-pwn' => 'pwn', 'i-tao' => 'tao',
        'i-tay' => 'tay', 'i-tsu' => 'tsu', 'no-bok' => 'nb', 'no-nyn' => 'nn', 'sgn-be-fr' => 'sfb', 'sgn-be-nl' => 'vgt',
        'sgn-ch-de' => 'sgg', 'zh-guoyu' => 'zh', 'zh-hakka' => 'hak', 'zh-min-nan' => 'nan', 'zh-xiang' => 'hsn'];
    public const BCP_KEYS = ['ca' => 'calendar', 'co' => 'collation', 'cu' => 'currency', 'nu' => 'numbers', 'kn' => 'colnumeric',
        'ks' => 'colstrength', 'kf' => 'colcasefirst', 'ka' => 'colalternate', 'tz' => 'timezone', 'hc' => 'hours', 'fw' => 'fw'];
    public const BCP_VALUES = ['calendar' => ['gregory' => 'gregorian', 'ethioaa' => 'ethiopic-amete-alem', 'islamicc' => 'islamic-civil'],
        'collation' => ['dict' => 'dictionary', 'gb2312' => 'gb2312han', 'phonebk' => 'phonebook', 'trad' => 'traditional'],
        'colstrength' => ['level1' => 'primary', 'level2' => 'secondary', 'level3' => 'tertiary', 'level4' => 'quaternary', 'identic' => 'identical']];

    /** the error names of intl_error_name() */
    public static function errorName(int $code): string
    {
        static $names = null;
        if ($names === null) {
            $names = [
               -128 => 'U_USING_FALLBACK_WARNING', -127 => 'U_USING_DEFAULT_WARNING',
               -126 => 'U_SAFECLONE_ALLOCATED_WARNING', -125 => 'U_STATE_OLD_WARNING',
               -124 => 'U_STRING_NOT_TERMINATED_WARNING', -123 => 'U_SORT_KEY_TOO_SHORT_WARNING',
               -122 => 'U_AMBIGUOUS_ALIAS_WARNING', -121 => 'U_DIFFERENT_UCA_VERSION', 0 => 'U_ZERO_ERROR',
               1 => 'U_ILLEGAL_ARGUMENT_ERROR', 2 => 'U_MISSING_RESOURCE_ERROR', 3 => 'U_INVALID_FORMAT_ERROR',
               4 => 'U_FILE_ACCESS_ERROR', 5 => 'U_INTERNAL_PROGRAM_ERROR', 6 => 'U_MESSAGE_PARSE_ERROR',
               7 => 'U_MEMORY_ALLOCATION_ERROR', 8 => 'U_INDEX_OUTOFBOUNDS_ERROR', 9 => 'U_PARSE_ERROR',
               10 => 'U_INVALID_CHAR_FOUND', 11 => 'U_TRUNCATED_CHAR_FOUND', 12 => 'U_ILLEGAL_CHAR_FOUND',
               13 => 'U_INVALID_TABLE_FORMAT', 14 => 'U_INVALID_TABLE_FILE', 15 => 'U_BUFFER_OVERFLOW_ERROR',
               16 => 'U_UNSUPPORTED_ERROR', 17 => 'U_RESOURCE_TYPE_MISMATCH', 18 => 'U_ILLEGAL_ESCAPE_SEQUENCE',
               19 => 'U_UNSUPPORTED_ESCAPE_SEQUENCE', 20 => 'U_NO_SPACE_AVAILABLE', 21 => 'U_CE_NOT_FOUND_ERROR',
               22 => 'U_PRIMARY_TOO_LONG_ERROR', 23 => 'U_STATE_TOO_OLD_ERROR', 24 => 'U_TOO_MANY_ALIASES_ERROR',
               25 => 'U_ENUM_OUT_OF_SYNC_ERROR', 26 => 'U_INVARIANT_CONVERSION_ERROR', 27 => 'U_INVALID_STATE_ERROR',
               28 => 'U_COLLATOR_VERSION_MISMATCH', 29 => 'U_USELESS_COLLATOR_ERROR', 30 => 'U_NO_WRITE_PERMISSION',
               65536 => 'U_BAD_VARIABLE_DEFINITION', 65537 => 'U_MALFORMED_RULE', 65538 => 'U_MALFORMED_SET',
               65539 => 'U_MALFORMED_SYMBOL_REFERENCE', 65540 => 'U_MALFORMED_UNICODE_ESCAPE',
               65541 => 'U_MALFORMED_VARIABLE_DEFINITION', 65542 => 'U_MALFORMED_VARIABLE_REFERENCE',
               65543 => 'U_MISMATCHED_SEGMENT_DELIMITERS', 65545 => 'U_MISPLACED_CURSOR_OFFSET',
               65546 => 'U_MISPLACED_QUANTIFIER', 65547 => 'U_MISSING_OPERATOR', 65548 => 'U_MISSING_SEGMENT_CLOSE',
               65549 => 'U_MULTIPLE_ANTE_CONTEXTS', 65550 => 'U_MULTIPLE_CURSORS', 65551 => 'U_MULTIPLE_POST_CONTEXTS',
               65552 => 'U_TRAILING_BACKSLASH', 65553 => 'U_UNDEFINED_SEGMENT_REFERENCE',
               65554 => 'U_UNDEFINED_VARIABLE', 65555 => 'U_UNQUOTED_SPECIAL', 65556 => 'U_UNTERMINATED_QUOTE',
               65557 => 'U_RULE_MASK_ERROR', 65558 => 'U_MISPLACED_COMPOUND_FILTER',
               65559 => 'U_MULTIPLE_COMPOUND_FILTERS', 65560 => 'U_INVALID_RBT_SYNTAX',
               65561 => 'U_INVALID_PROPERTY_PATTERN', 65562 => 'U_MALFORMED_PRAGMA', 65563 => 'U_UNCLOSED_SEGMENT',
               65564 => 'U_ILLEGAL_CHAR_IN_SEGMENT', 65565 => 'U_VARIABLE_RANGE_EXHAUSTED',
               65566 => 'U_VARIABLE_RANGE_OVERLAP', 65567 => 'U_ILLEGAL_CHARACTER',
               65568 => 'U_INTERNAL_TRANSLITERATOR_ERROR', 65569 => 'U_INVALID_ID', 65570 => 'U_INVALID_FUNCTION',
               65792 => 'U_UNEXPECTED_TOKEN', 65793 => 'U_MULTIPLE_DECIMAL_SEPARATORS',
               65794 => 'U_MULTIPLE_EXPONENTIAL_SYMBOLS', 65795 => 'U_MALFORMED_EXPONENTIAL_PATTERN',
               65796 => 'U_MULTIPLE_PERCENT_SYMBOLS', 65797 => 'U_MULTIPLE_PERMILL_SYMBOLS',
               65798 => 'U_MULTIPLE_PAD_SPECIFIERS', 65799 => 'U_PATTERN_SYNTAX_ERROR',
               65800 => 'U_ILLEGAL_PAD_POSITION', 65801 => 'U_UNMATCHED_BRACES', 65802 => 'U_UNSUPPORTED_PROPERTY',
               65803 => 'U_UNSUPPORTED_ATTRIBUTE', 66048 => 'U_BRK_INTERNAL_ERROR',
               66049 => 'U_BRK_HEX_DIGITS_EXPECTED', 66050 => 'U_BRK_SEMICOLON_EXPECTED', 66051 => 'U_BRK_RULE_SYNTAX',
               66052 => 'U_BRK_UNCLOSED_SET', 66053 => 'U_BRK_ASSIGN_ERROR', 66054 => 'U_BRK_VARIABLE_REDFINITION',
               66055 => 'U_BRK_MISMATCHED_PAREN', 66056 => 'U_BRK_NEW_LINE_IN_QUOTED_STRING',
               66057 => 'U_BRK_UNDEFINED_VARIABLE', 66058 => 'U_BRK_INIT_ERROR', 66059 => 'U_BRK_RULE_EMPTY_SET',
               66060 => 'U_BRK_UNRECOGNIZED_OPTION', 66061 => 'U_BRK_MALFORMED_RULE_TAG',
               66304 => 'U_REGEX_INTERNAL_ERROR', 66305 => 'U_REGEX_RULE_SYNTAX', 66306 => 'U_REGEX_INVALID_STATE',
               66307 => 'U_REGEX_BAD_ESCAPE_SEQUENCE', 66308 => 'U_REGEX_PROPERTY_SYNTAX',
               66309 => 'U_REGEX_UNIMPLEMENTED', 66310 => 'U_REGEX_MISMATCHED_PAREN',
               66311 => 'U_REGEX_NUMBER_TOO_BIG', 66312 => 'U_REGEX_BAD_INTERVAL', 66313 => 'U_REGEX_MAX_LT_MIN',
               66314 => 'U_REGEX_INVALID_BACK_REF', 66315 => 'U_REGEX_INVALID_FLAG',
               66317 => 'U_REGEX_SET_CONTAINS_STRING', 66560 => 'U_STRINGPREP_PROHIBITED_ERROR',
               66561 => 'U_STRINGPREP_UNASSIGNED_ERROR', 66562 => 'U_STRINGPREP_CHECK_BIDI_ERROR',
               66563 => 'U_IDNA_STD3_ASCII_RULES_ERROR', 66564 => 'U_IDNA_ACE_PREFIX_ERROR',
               66565 => 'U_IDNA_VERIFICATION_ERROR', 66566 => 'U_IDNA_LABEL_TOO_LONG_ERROR',
               66567 => 'U_IDNA_ZERO_LENGTH_LABEL_ERROR', 66568 => 'U_IDNA_DOMAIN_NAME_TOO_LONG_ERROR',
            ];
        }
        return $names[$code] ?? '[BOGUS UErrorCode]';
    }
}

function intl_get_error_code(): int
{
    return __Intl::$code;
}

function intl_get_error_message(): string
{
    return __Intl::$msg;
}

function intl_is_failure(int $errorCode): bool
{
    return $errorCode > 0;
}

function intl_error_name(int $errorCode): string
{
    return __Intl::errorName($errorCode);
}
