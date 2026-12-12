<?php
// phpn: Normalizer, grapheme_*, IntlChar and idn_* without ICU (docs/language/intl.md). The Unicode data and the
// algorithms (normalization, case mapping, grapheme clusters) are C: runtime/mod_intl_uni.c.

class Normalizer
{
    public const FORM_D = 4;
    public const NFD = 4;
    public const FORM_KD = 8;
    public const NFKD = 8;
    public const FORM_C = 16;
    public const NFC = 16;
    public const FORM_KC = 32;
    public const NFKC = 32;
    public const FORM_KC_CF = 48;
    public const NFKC_CF = 48;

    private static function mode(int $form, string $fn): int
    {
        return match ($form) {
            self::FORM_D => 0,
            self::FORM_KD => 1,
            self::FORM_C => 2,
            self::FORM_KC => 3,
            self::FORM_KC_CF => 4,
            default => throw new ValueError("$fn(): Argument #2 (\$form) must be a a valid normalization form"),
        };
    }

    public static function normalize(string $string, int $form = self::FORM_C): string|false
    {
        $m = self::mode($form, 'Normalizer::normalize');
        __Intl::ok();
        if ($m === 4) {
            $r = __uni_norm($string, 3);
            if ($r !== null) {
                $r = __uni_norm(__uni_case($r, 3), 3);
            }
        } else {
            $r = __uni_norm($string, $m);
        }
        if ($r === null) {
            __Intl::error(10, 'Error converting input string to UTF-16');
            return false;
        }
        return $r;
    }

    public static function isNormalized(string $string, int $form = self::FORM_C): bool
    {
        $r = self::normalize($string, $form);
        return $r !== false && $r === $string;
    }

    public static function getRawDecomposition(string $string, int $form = self::FORM_C): ?string
    {
        self::mode($form, 'Normalizer::getRawDecomposition');
        $cps = __IntlText::cps($string);
        if ($cps === null || count($cps) !== 1) {
            return null;
        }
        return __uni_rawdec($cps[0], $form === self::FORM_KC || $form === self::FORM_KD || $form === self::FORM_KC_CF ? 1 : 0);
    }
}

function normalizer_normalize(string $string, int $form = Normalizer::FORM_C): string|false
{
    return Normalizer::normalize($string, $form);
}

function normalizer_is_normalized(string $string, int $form = Normalizer::FORM_C): bool
{
    return Normalizer::isNormalized($string, $form);
}

function normalizer_get_raw_decomposition(string $string, int $form = Normalizer::FORM_C): ?string
{
    return Normalizer::getRawDecomposition($string, $form);
}

/** shared helpers: code points, grapheme clusters */
final class __IntlText
{
    /** code points of a UTF-8 string, null when malformed */
    public static function cps(string $s): ?array
    {
        if (!mb_check_encoding($s, 'UTF-8')) {
            return null;
        }
        $out = [];
        $n = strlen($s);
        for ($i = 0; $i < $n;) {
            $c = ord($s[$i]);
            if ($c < 0x80) {
                $out[] = $c;
                $i++;
            } elseif ($c < 0xE0) {
                $out[] = ($c & 0x1F) << 6 | (ord($s[$i + 1]) & 0x3F);
                $i += 2;
            } elseif ($c < 0xF0) {
                $out[] = ($c & 0x0F) << 12 | (ord($s[$i + 1]) & 0x3F) << 6 | (ord($s[$i + 2]) & 0x3F);
                $i += 3;
            } else {
                $out[] = ($c & 0x07) << 18 | (ord($s[$i + 1]) & 0x3F) << 12 | (ord($s[$i + 2]) & 0x3F) << 6 | (ord($s[$i + 3]) & 0x3F);
                $i += 4;
            }
        }
        return $out;
    }

    public static function chr(int $cp): string
    {
        if ($cp < 0x80) {
            return chr($cp);
        }
        if ($cp < 0x800) {
            return chr(0xC0 | $cp >> 6) . chr(0x80 | $cp & 0x3F);
        }
        if ($cp < 0x10000) {
            return chr(0xE0 | $cp >> 12) . chr(0x80 | $cp >> 6 & 0x3F) . chr(0x80 | $cp & 0x3F);
        }
        return chr(0xF0 | $cp >> 18) . chr(0x80 | $cp >> 12 & 0x3F) . chr(0x80 | $cp >> 6 & 0x3F) . chr(0x80 | $cp & 0x3F);
    }

    /** the grapheme clusters of a string, null when it is not valid UTF-8 */
    public static function graphemes(string $s): ?array
    {
        $b = __uni_breaks($s);
        if ($b === null) {
            return null;
        }
        $out = [];
        $n = count($b);
        for ($i = 0; $i + 1 < $n; $i++) {
            $out[] = substr($s, $b[$i], $b[$i + 1] - $b[$i]);
        }
        return $out;
    }

    /** byte offsets of the grapheme boundaries */
    public static function breaks(string $s): ?array
    {
        return __uni_breaks($s);
    }

    /** PHP's fast path: ASCII without CR LF */
    public static function ascii(string $s): bool
    {
        return !preg_match('/[\x80-\xff]|\r\n/', $s);
    }

    public static function fold(string $s): string
    {
        return __uni_case($s, 3);
    }

    /** text as ICU's string search compares it: canonically decomposed, format characters (ZWJ ...) ignored */
    public static function searchKey(string $s, bool $icase): string
    {
        $s = (string)__uni_norm($icase ? __uni_case($s, 3) : $s, 0);
        return preg_replace('/\p{Cf}/u', '', $s) ?? $s;
    }
}

function grapheme_strlen(string $string): int|false|null
{
    if (__IntlText::ascii($string)) {
        return strlen($string);
    }
    $b = __IntlText::breaks($string);
    if ($b === null) {
        __Intl::error(10, 'grapheme_strlen: Invalid string');
        return false;
    }
    return max(0, count($b) - 1);
}

/** shared search of grapheme_strpos & co.: the grapheme index of the first/last match at or after $offset */
function __grapheme_find(string $fn, string $haystack, string $needle, int $offset, bool $icase, bool $last): int|false
{
    $h = __IntlText::graphemes($haystack);
    $n = __IntlText::graphemes($needle);
    if ($h === null || $n === null) {
        return false;
    }
    $hc = count($h);
    if ($offset > $hc || $offset < -$hc) {
        throw new ValueError("$fn(): Argument #3 (\$offset) must be contained in argument #1 (\$haystack)");
    }
    $nc = count($n);
    $target = __IntlText::searchKey(implode('', $n), $icase);
    $from = 0;
    $to = $hc - $nc;
    if ($last) {
        if ($offset >= 0) {
            $from = $offset;
        } else {
            $to = min($to, $hc + $offset);
        }
    } else {
        $from = $offset >= 0 ? $offset : $hc + $offset;
    }
    if ($nc === 0) {
        return $last ? max($from, $to) : $from;
    }
    if ($from > $to) {
        return false;
    }
    $positions = range($from, $to);
    if ($last) {
        $positions = array_reverse($positions);
    }
    foreach ($positions as $i) {
        if ($i < 0 || $i + $nc > $hc) {
            continue;
        }
        if (__IntlText::searchKey(implode('', array_slice($h, $i, $nc)), $icase) === $target) {
            return $i;
        }
    }
    return false;
}

function grapheme_strpos(string $haystack, string $needle, int $offset = 0): int|false
{
    if (__IntlText::ascii($haystack) && __IntlText::ascii($needle)) {
        return strpos($haystack, $needle, $offset);
    }
    return __grapheme_find('grapheme_strpos', $haystack, $needle, $offset, false, false);
}

function grapheme_stripos(string $haystack, string $needle, int $offset = 0): int|false
{
    if (__IntlText::ascii($haystack) && __IntlText::ascii($needle)) {
        return stripos($haystack, $needle, $offset);
    }
    return __grapheme_find('grapheme_stripos', $haystack, $needle, $offset, true, false);
}

function grapheme_strrpos(string $haystack, string $needle, int $offset = 0): int|false
{
    if (__IntlText::ascii($haystack) && __IntlText::ascii($needle)) {
        return strrpos($haystack, $needle, $offset);
    }
    return __grapheme_find('grapheme_strrpos', $haystack, $needle, $offset, false, true);
}

function grapheme_strripos(string $haystack, string $needle, int $offset = 0): int|false
{
    if (__IntlText::ascii($haystack) && __IntlText::ascii($needle)) {
        return strripos($haystack, $needle, $offset);
    }
    return __grapheme_find('grapheme_strripos', $haystack, $needle, $offset, true, true);
}

function grapheme_substr(string $string, int $offset, ?int $length = null): string|false
{
    if (__IntlText::ascii($string)) {
        return substr($string, $offset, $length);
    }
    $g = __IntlText::graphemes($string);
    if ($g === null) {
        __Intl::error(10, 'grapheme_substr: Invalid string');
        return false;
    }
    $n = count($g);
    if ($offset < 0) {
        $offset = max(0, $n + $offset);
    }
    if ($offset > $n) {
        return '';
    }
    if ($length === null) {
        $length = $n - $offset;
    } elseif ($length < 0) {
        $length = max(0, $n - $offset + $length);
    }
    return implode('', array_slice($g, $offset, $length));
}

function __grapheme_strstr(string $fn, string $haystack, string $needle, bool $beforeNeedle, bool $icase): string|false
{
    $pos = $icase ? grapheme_stripos($haystack, $needle) : grapheme_strpos($haystack, $needle);
    if ($pos === false) {
        return false;
    }
    if (__IntlText::ascii($haystack) && __IntlText::ascii($needle)) {
        return $beforeNeedle ? substr($haystack, 0, $pos) : substr($haystack, $pos);
    }
    $g = __IntlText::graphemes($haystack);
    return $beforeNeedle ? implode('', array_slice($g, 0, $pos)) : implode('', array_slice($g, $pos));
}

function grapheme_strstr(string $haystack, string $needle, bool $beforeNeedle = false): string|false
{
    return __grapheme_strstr('grapheme_strstr', $haystack, $needle, $beforeNeedle, false);
}

function grapheme_stristr(string $haystack, string $needle, bool $beforeNeedle = false): string|false
{
    return __grapheme_strstr('grapheme_stristr', $haystack, $needle, $beforeNeedle, true);
}

function grapheme_extract(string $haystack, int $size, int $type = GRAPHEME_EXTR_COUNT, int $offset = 0, &$next = null): string|false
{
    if ($type < 0 || $type > 2) {
        throw new ValueError('grapheme_extract(): Argument #3 ($type) must be one of GRAPHEME_EXTR_COUNT, GRAPHEME_EXTR_MAXBYTES, or GRAPHEME_EXTR_MAXCHARS');
    }
    $len = strlen($haystack);
    if ($offset < 0) {
        $offset += $len;
    }
    if ($offset < 0 || $offset > $len) {
        throw new ValueError('grapheme_extract(): Argument #4 ($offset) must be contained in argument #1 ($haystack)');
    }
    if ($size < 0) {
        throw new ValueError('grapheme_extract(): Argument #2 ($size) must be greater than or equal to 0');
    }
    // start at a character boundary
    $start = $offset;
    while ($offset < $len && (ord($haystack[$offset]) & 0xC0) === 0x80) {
        $offset++;
    }
    $rest = substr($haystack, $offset);
    $b = __IntlText::breaks($rest);
    if ($b === null) {
        return false;
    }
    $end = 0;
    $count = count($b);
    for ($i = 1; $i < $count; $i++) {
        $cand = $b[$i];
        $ok = match ($type) {
            GRAPHEME_EXTR_COUNT => $i <= $size,
            GRAPHEME_EXTR_MAXBYTES => $cand <= $size,
            default => mb_strlen(substr($rest, 0, $cand), 'UTF-8') <= $size,
        };
        if (!$ok) {
            break;
        }
        $end = $cand;
    }
    $next = $start + $end; // PHP counts from the requested offset, even when it was inside a character
    return substr($rest, 0, $end);
}

/** PHP 8.4: the string in chunks of $length grapheme clusters */
function grapheme_str_split(string $string, int $length = 1): array|false
{
    if ($length <= 0 || $length > 1073741823) {
        throw new ValueError('grapheme_str_split(): Argument #2 ($length) must be greater than 0 and less than or equal to 1073741823');
    }
    if ($string === '') {
        return [];
    }
    $b = __IntlText::breaks($string);
    if ($b === null) {
        __Intl::error(1, 'grapheme_str_split: unable to open UTF-8 text');
        return false;
    }
    $out = [];
    $n = count($b) - 1;
    for ($i = 0; $i < $n; $i += $length) {
        $from = $b[$i];
        $to = $b[min($n, $i + $length)];
        $out[] = substr($string, $from, $to - $from);
    }
    return $out;
}

class IntlChar
{
    public const UNICODE_VERSION = '15.1';
    public const CODEPOINT_MIN = 0;
    public const CODEPOINT_MAX = 1114111;
    public const NO_NUMERIC_VALUE = -123456789.0;
    public const PROPERTY_ALPHABETIC = 0;
    public const PROPERTY_BINARY_START = 0;
    public const PROPERTY_ASCII_HEX_DIGIT = 1;
    public const PROPERTY_BIDI_CONTROL = 2;
    public const PROPERTY_BIDI_MIRRORED = 3;
    public const PROPERTY_DASH = 4;
    public const PROPERTY_DEFAULT_IGNORABLE_CODE_POINT = 5;
    public const PROPERTY_DEPRECATED = 6;
    public const PROPERTY_DIACRITIC = 7;
    public const PROPERTY_EXTENDER = 8;
    public const PROPERTY_FULL_COMPOSITION_EXCLUSION = 9;
    public const PROPERTY_GRAPHEME_BASE = 10;
    public const PROPERTY_GRAPHEME_EXTEND = 11;
    public const PROPERTY_GRAPHEME_LINK = 12;
    public const PROPERTY_HEX_DIGIT = 13;
    public const PROPERTY_HYPHEN = 14;
    public const PROPERTY_ID_CONTINUE = 15;
    public const PROPERTY_ID_START = 16;
    public const PROPERTY_IDEOGRAPHIC = 17;
    public const PROPERTY_IDS_BINARY_OPERATOR = 18;
    public const PROPERTY_IDS_TRINARY_OPERATOR = 19;
    public const PROPERTY_JOIN_CONTROL = 20;
    public const PROPERTY_LOGICAL_ORDER_EXCEPTION = 21;
    public const PROPERTY_LOWERCASE = 22;
    public const PROPERTY_MATH = 23;
    public const PROPERTY_NONCHARACTER_CODE_POINT = 24;
    public const PROPERTY_QUOTATION_MARK = 25;
    public const PROPERTY_RADICAL = 26;
    public const PROPERTY_SOFT_DOTTED = 27;
    public const PROPERTY_TERMINAL_PUNCTUATION = 28;
    public const PROPERTY_UNIFIED_IDEOGRAPH = 29;
    public const PROPERTY_UPPERCASE = 30;
    public const PROPERTY_WHITE_SPACE = 31;
    public const PROPERTY_XID_CONTINUE = 32;
    public const PROPERTY_XID_START = 33;
    public const PROPERTY_CASE_SENSITIVE = 34;
    public const PROPERTY_S_TERM = 35;
    public const PROPERTY_VARIATION_SELECTOR = 36;
    public const PROPERTY_NFD_INERT = 37;
    public const PROPERTY_NFKD_INERT = 38;
    public const PROPERTY_NFC_INERT = 39;
    public const PROPERTY_NFKC_INERT = 40;
    public const PROPERTY_SEGMENT_STARTER = 41;
    public const PROPERTY_PATTERN_SYNTAX = 42;
    public const PROPERTY_PATTERN_WHITE_SPACE = 43;
    public const PROPERTY_POSIX_ALNUM = 44;
    public const PROPERTY_POSIX_BLANK = 45;
    public const PROPERTY_POSIX_GRAPH = 46;
    public const PROPERTY_POSIX_PRINT = 47;
    public const PROPERTY_POSIX_XDIGIT = 48;
    public const PROPERTY_CASED = 49;
    public const PROPERTY_CASE_IGNORABLE = 50;
    public const PROPERTY_CHANGES_WHEN_LOWERCASED = 51;
    public const PROPERTY_CHANGES_WHEN_UPPERCASED = 52;
    public const PROPERTY_CHANGES_WHEN_TITLECASED = 53;
    public const PROPERTY_CHANGES_WHEN_CASEFOLDED = 54;
    public const PROPERTY_CHANGES_WHEN_CASEMAPPED = 55;
    public const PROPERTY_CHANGES_WHEN_NFKC_CASEFOLDED = 56;
    public const PROPERTY_BINARY_LIMIT = 75;
    public const PROPERTY_BIDI_CLASS = 4096;
    public const PROPERTY_INT_START = 4096;
    public const PROPERTY_BLOCK = 4097;
    public const PROPERTY_CANONICAL_COMBINING_CLASS = 4098;
    public const PROPERTY_DECOMPOSITION_TYPE = 4099;
    public const PROPERTY_EAST_ASIAN_WIDTH = 4100;
    public const PROPERTY_GENERAL_CATEGORY = 4101;
    public const PROPERTY_JOINING_GROUP = 4102;
    public const PROPERTY_JOINING_TYPE = 4103;
    public const PROPERTY_LINE_BREAK = 4104;
    public const PROPERTY_NUMERIC_TYPE = 4105;
    public const PROPERTY_SCRIPT = 4106;
    public const PROPERTY_HANGUL_SYLLABLE_TYPE = 4107;
    public const PROPERTY_NFD_QUICK_CHECK = 4108;
    public const PROPERTY_NFKD_QUICK_CHECK = 4109;
    public const PROPERTY_NFC_QUICK_CHECK = 4110;
    public const PROPERTY_NFKC_QUICK_CHECK = 4111;
    public const PROPERTY_LEAD_CANONICAL_COMBINING_CLASS = 4112;
    public const PROPERTY_TRAIL_CANONICAL_COMBINING_CLASS = 4113;
    public const PROPERTY_GRAPHEME_CLUSTER_BREAK = 4114;
    public const PROPERTY_SENTENCE_BREAK = 4115;
    public const PROPERTY_WORD_BREAK = 4116;
    public const PROPERTY_BIDI_PAIRED_BRACKET_TYPE = 4117;
    public const PROPERTY_INT_LIMIT = 4121;
    public const PROPERTY_GENERAL_CATEGORY_MASK = 8192;
    public const PROPERTY_MASK_START = 8192;
    public const PROPERTY_MASK_LIMIT = 8193;
    public const PROPERTY_NUMERIC_VALUE = 12288;
    public const PROPERTY_DOUBLE_START = 12288;
    public const PROPERTY_DOUBLE_LIMIT = 12289;
    public const PROPERTY_AGE = 16384;
    public const PROPERTY_STRING_START = 16384;
    public const PROPERTY_BIDI_MIRRORING_GLYPH = 16385;
    public const PROPERTY_CASE_FOLDING = 16386;
    public const PROPERTY_ISO_COMMENT = 16387;
    public const PROPERTY_LOWERCASE_MAPPING = 16388;
    public const PROPERTY_NAME = 16389;
    public const PROPERTY_SIMPLE_CASE_FOLDING = 16390;
    public const PROPERTY_SIMPLE_LOWERCASE_MAPPING = 16391;
    public const PROPERTY_SIMPLE_TITLECASE_MAPPING = 16392;
    public const PROPERTY_SIMPLE_UPPERCASE_MAPPING = 16393;
    public const PROPERTY_TITLECASE_MAPPING = 16394;
    public const PROPERTY_UNICODE_1_NAME = 16395;
    public const PROPERTY_UPPERCASE_MAPPING = 16396;
    public const PROPERTY_BIDI_PAIRED_BRACKET = 16397;
    public const PROPERTY_STRING_LIMIT = 16398;
    public const PROPERTY_SCRIPT_EXTENSIONS = 28672;
    public const PROPERTY_OTHER_PROPERTY_START = 28672;
    public const PROPERTY_OTHER_PROPERTY_LIMIT = 28673;
    public const PROPERTY_INVALID_CODE = -1;
    public const CHAR_CATEGORY_UNASSIGNED = 0;
    public const CHAR_CATEGORY_GENERAL_OTHER_TYPES = 0;
    public const CHAR_CATEGORY_UPPERCASE_LETTER = 1;
    public const CHAR_CATEGORY_LOWERCASE_LETTER = 2;
    public const CHAR_CATEGORY_TITLECASE_LETTER = 3;
    public const CHAR_CATEGORY_MODIFIER_LETTER = 4;
    public const CHAR_CATEGORY_OTHER_LETTER = 5;
    public const CHAR_CATEGORY_NON_SPACING_MARK = 6;
    public const CHAR_CATEGORY_ENCLOSING_MARK = 7;
    public const CHAR_CATEGORY_COMBINING_SPACING_MARK = 8;
    public const CHAR_CATEGORY_DECIMAL_DIGIT_NUMBER = 9;
    public const CHAR_CATEGORY_LETTER_NUMBER = 10;
    public const CHAR_CATEGORY_OTHER_NUMBER = 11;
    public const CHAR_CATEGORY_SPACE_SEPARATOR = 12;
    public const CHAR_CATEGORY_LINE_SEPARATOR = 13;
    public const CHAR_CATEGORY_PARAGRAPH_SEPARATOR = 14;
    public const CHAR_CATEGORY_CONTROL_CHAR = 15;
    public const CHAR_CATEGORY_FORMAT_CHAR = 16;
    public const CHAR_CATEGORY_PRIVATE_USE_CHAR = 17;
    public const CHAR_CATEGORY_SURROGATE = 18;
    public const CHAR_CATEGORY_DASH_PUNCTUATION = 19;
    public const CHAR_CATEGORY_START_PUNCTUATION = 20;
    public const CHAR_CATEGORY_END_PUNCTUATION = 21;
    public const CHAR_CATEGORY_CONNECTOR_PUNCTUATION = 22;
    public const CHAR_CATEGORY_OTHER_PUNCTUATION = 23;
    public const CHAR_CATEGORY_MATH_SYMBOL = 24;
    public const CHAR_CATEGORY_CURRENCY_SYMBOL = 25;
    public const CHAR_CATEGORY_MODIFIER_SYMBOL = 26;
    public const CHAR_CATEGORY_OTHER_SYMBOL = 27;
    public const CHAR_CATEGORY_INITIAL_PUNCTUATION = 28;
    public const CHAR_CATEGORY_FINAL_PUNCTUATION = 29;
    public const CHAR_CATEGORY_CHAR_CATEGORY_COUNT = 30;
    public const CHAR_DIRECTION_LEFT_TO_RIGHT = 0;
    public const CHAR_DIRECTION_RIGHT_TO_LEFT = 1;
    public const CHAR_DIRECTION_EUROPEAN_NUMBER = 2;
    public const CHAR_DIRECTION_EUROPEAN_NUMBER_SEPARATOR = 3;
    public const CHAR_DIRECTION_EUROPEAN_NUMBER_TERMINATOR = 4;
    public const CHAR_DIRECTION_ARABIC_NUMBER = 5;
    public const CHAR_DIRECTION_COMMON_NUMBER_SEPARATOR = 6;
    public const CHAR_DIRECTION_BLOCK_SEPARATOR = 7;
    public const CHAR_DIRECTION_SEGMENT_SEPARATOR = 8;
    public const CHAR_DIRECTION_WHITE_SPACE_NEUTRAL = 9;
    public const CHAR_DIRECTION_OTHER_NEUTRAL = 10;
    public const CHAR_DIRECTION_LEFT_TO_RIGHT_EMBEDDING = 11;
    public const CHAR_DIRECTION_LEFT_TO_RIGHT_OVERRIDE = 12;
    public const CHAR_DIRECTION_RIGHT_TO_LEFT_ARABIC = 13;
    public const CHAR_DIRECTION_RIGHT_TO_LEFT_EMBEDDING = 14;
    public const CHAR_DIRECTION_RIGHT_TO_LEFT_OVERRIDE = 15;
    public const CHAR_DIRECTION_POP_DIRECTIONAL_FORMAT = 16;
    public const CHAR_DIRECTION_DIR_NON_SPACING_MARK = 17;
    public const CHAR_DIRECTION_BOUNDARY_NEUTRAL = 18;
    public const CHAR_DIRECTION_FIRST_STRONG_ISOLATE = 19;
    public const CHAR_DIRECTION_LEFT_TO_RIGHT_ISOLATE = 20;
    public const CHAR_DIRECTION_RIGHT_TO_LEFT_ISOLATE = 21;
    public const CHAR_DIRECTION_POP_DIRECTIONAL_ISOLATE = 22;
    public const CHAR_DIRECTION_CHAR_DIRECTION_COUNT = 23;
    public const BLOCK_CODE_NO_BLOCK = 0;
    public const BLOCK_CODE_BASIC_LATIN = 1;
    public const BLOCK_CODE_LATIN_1_SUPPLEMENT = 2;
    public const BLOCK_CODE_LATIN_EXTENDED_A = 3;
    public const BLOCK_CODE_LATIN_EXTENDED_B = 4;
    public const BLOCK_CODE_IPA_EXTENSIONS = 5;
    public const BLOCK_CODE_SPACING_MODIFIER_LETTERS = 6;
    public const BLOCK_CODE_COMBINING_DIACRITICAL_MARKS = 7;
    public const BLOCK_CODE_GREEK = 8;
    public const BLOCK_CODE_CYRILLIC = 9;
    public const BLOCK_CODE_ARMENIAN = 10;
    public const BLOCK_CODE_HEBREW = 11;
    public const BLOCK_CODE_ARABIC = 12;
    public const BLOCK_CODE_SYRIAC = 13;
    public const BLOCK_CODE_THAANA = 14;
    public const BLOCK_CODE_DEVANAGARI = 15;
    public const BLOCK_CODE_BENGALI = 16;
    public const BLOCK_CODE_GURMUKHI = 17;
    public const BLOCK_CODE_GUJARATI = 18;
    public const BLOCK_CODE_ORIYA = 19;
    public const BLOCK_CODE_TAMIL = 20;
    public const BLOCK_CODE_TELUGU = 21;
    public const BLOCK_CODE_KANNADA = 22;
    public const BLOCK_CODE_MALAYALAM = 23;
    public const BLOCK_CODE_SINHALA = 24;
    public const BLOCK_CODE_THAI = 25;
    public const BLOCK_CODE_LAO = 26;
    public const BLOCK_CODE_TIBETAN = 27;
    public const BLOCK_CODE_MYANMAR = 28;
    public const BLOCK_CODE_GEORGIAN = 29;
    public const BLOCK_CODE_HANGUL_JAMO = 30;
    public const BLOCK_CODE_ETHIOPIC = 31;
    public const BLOCK_CODE_CHEROKEE = 32;
    public const BLOCK_CODE_UNIFIED_CANADIAN_ABORIGINAL_SYLLABICS = 33;
    public const BLOCK_CODE_OGHAM = 34;
    public const BLOCK_CODE_RUNIC = 35;
    public const BLOCK_CODE_KHMER = 36;
    public const BLOCK_CODE_MONGOLIAN = 37;
    public const BLOCK_CODE_LATIN_EXTENDED_ADDITIONAL = 38;
    public const BLOCK_CODE_GREEK_EXTENDED = 39;
    public const BLOCK_CODE_GENERAL_PUNCTUATION = 40;
    public const BLOCK_CODE_SUPERSCRIPTS_AND_SUBSCRIPTS = 41;
    public const BLOCK_CODE_CURRENCY_SYMBOLS = 42;
    public const BLOCK_CODE_COMBINING_MARKS_FOR_SYMBOLS = 43;
    public const BLOCK_CODE_LETTERLIKE_SYMBOLS = 44;
    public const BLOCK_CODE_NUMBER_FORMS = 45;
    public const BLOCK_CODE_ARROWS = 46;
    public const BLOCK_CODE_MATHEMATICAL_OPERATORS = 47;
    public const BLOCK_CODE_MISCELLANEOUS_TECHNICAL = 48;
    public const BLOCK_CODE_CONTROL_PICTURES = 49;
    public const BLOCK_CODE_OPTICAL_CHARACTER_RECOGNITION = 50;
    public const BLOCK_CODE_ENCLOSED_ALPHANUMERICS = 51;
    public const BLOCK_CODE_BOX_DRAWING = 52;
    public const BLOCK_CODE_BLOCK_ELEMENTS = 53;
    public const BLOCK_CODE_GEOMETRIC_SHAPES = 54;
    public const BLOCK_CODE_MISCELLANEOUS_SYMBOLS = 55;
    public const BLOCK_CODE_DINGBATS = 56;
    public const BLOCK_CODE_BRAILLE_PATTERNS = 57;
    public const BLOCK_CODE_CJK_RADICALS_SUPPLEMENT = 58;
    public const BLOCK_CODE_KANGXI_RADICALS = 59;
    public const BLOCK_CODE_IDEOGRAPHIC_DESCRIPTION_CHARACTERS = 60;
    public const BLOCK_CODE_CJK_SYMBOLS_AND_PUNCTUATION = 61;
    public const BLOCK_CODE_HIRAGANA = 62;
    public const BLOCK_CODE_KATAKANA = 63;
    public const BLOCK_CODE_BOPOMOFO = 64;
    public const BLOCK_CODE_HANGUL_COMPATIBILITY_JAMO = 65;
    public const BLOCK_CODE_KANBUN = 66;
    public const BLOCK_CODE_BOPOMOFO_EXTENDED = 67;
    public const BLOCK_CODE_ENCLOSED_CJK_LETTERS_AND_MONTHS = 68;
    public const BLOCK_CODE_CJK_COMPATIBILITY = 69;
    public const BLOCK_CODE_CJK_UNIFIED_IDEOGRAPHS_EXTENSION_A = 70;
    public const BLOCK_CODE_CJK_UNIFIED_IDEOGRAPHS = 71;
    public const BLOCK_CODE_YI_SYLLABLES = 72;
    public const BLOCK_CODE_YI_RADICALS = 73;
    public const BLOCK_CODE_HANGUL_SYLLABLES = 74;
    public const BLOCK_CODE_HIGH_SURROGATES = 75;
    public const BLOCK_CODE_HIGH_PRIVATE_USE_SURROGATES = 76;
    public const BLOCK_CODE_LOW_SURROGATES = 77;
    public const BLOCK_CODE_PRIVATE_USE_AREA = 78;
    public const BLOCK_CODE_PRIVATE_USE = 78;
    public const BLOCK_CODE_CJK_COMPATIBILITY_IDEOGRAPHS = 79;
    public const BLOCK_CODE_ALPHABETIC_PRESENTATION_FORMS = 80;
    public const BLOCK_CODE_ARABIC_PRESENTATION_FORMS_A = 81;
    public const BLOCK_CODE_COMBINING_HALF_MARKS = 82;
    public const BLOCK_CODE_CJK_COMPATIBILITY_FORMS = 83;
    public const BLOCK_CODE_SMALL_FORM_VARIANTS = 84;
    public const BLOCK_CODE_ARABIC_PRESENTATION_FORMS_B = 85;
    public const BLOCK_CODE_SPECIALS = 86;
    public const BLOCK_CODE_HALFWIDTH_AND_FULLWIDTH_FORMS = 87;
    public const BLOCK_CODE_OLD_ITALIC = 88;
    public const BLOCK_CODE_GOTHIC = 89;
    public const BLOCK_CODE_DESERET = 90;
    public const BLOCK_CODE_BYZANTINE_MUSICAL_SYMBOLS = 91;
    public const BLOCK_CODE_MUSICAL_SYMBOLS = 92;
    public const BLOCK_CODE_MATHEMATICAL_ALPHANUMERIC_SYMBOLS = 93;
    public const BLOCK_CODE_CJK_UNIFIED_IDEOGRAPHS_EXTENSION_B = 94;
    public const BLOCK_CODE_CJK_COMPATIBILITY_IDEOGRAPHS_SUPPLEMENT = 95;
    public const BLOCK_CODE_TAGS = 96;
    public const BLOCK_CODE_CYRILLIC_SUPPLEMENT = 97;
    public const BLOCK_CODE_CYRILLIC_SUPPLEMENTARY = 97;
    public const BLOCK_CODE_TAGALOG = 98;
    public const BLOCK_CODE_HANUNOO = 99;
    public const BLOCK_CODE_BUHID = 100;
    public const BLOCK_CODE_TAGBANWA = 101;
    public const BLOCK_CODE_MISCELLANEOUS_MATHEMATICAL_SYMBOLS_A = 102;
    public const BLOCK_CODE_SUPPLEMENTAL_ARROWS_A = 103;
    public const BLOCK_CODE_SUPPLEMENTAL_ARROWS_B = 104;
    public const BLOCK_CODE_MISCELLANEOUS_MATHEMATICAL_SYMBOLS_B = 105;
    public const BLOCK_CODE_SUPPLEMENTAL_MATHEMATICAL_OPERATORS = 106;
    public const BLOCK_CODE_KATAKANA_PHONETIC_EXTENSIONS = 107;
    public const BLOCK_CODE_VARIATION_SELECTORS = 108;
    public const BLOCK_CODE_SUPPLEMENTARY_PRIVATE_USE_AREA_A = 109;
    public const BLOCK_CODE_SUPPLEMENTARY_PRIVATE_USE_AREA_B = 110;
    public const BLOCK_CODE_LIMBU = 111;
    public const BLOCK_CODE_TAI_LE = 112;
    public const BLOCK_CODE_KHMER_SYMBOLS = 113;
    public const BLOCK_CODE_PHONETIC_EXTENSIONS = 114;
    public const BLOCK_CODE_MISCELLANEOUS_SYMBOLS_AND_ARROWS = 115;
    public const BLOCK_CODE_YIJING_HEXAGRAM_SYMBOLS = 116;
    public const BLOCK_CODE_LINEAR_B_SYLLABARY = 117;
    public const BLOCK_CODE_LINEAR_B_IDEOGRAMS = 118;
    public const BLOCK_CODE_AEGEAN_NUMBERS = 119;
    public const BLOCK_CODE_UGARITIC = 120;
    public const BLOCK_CODE_SHAVIAN = 121;
    public const BLOCK_CODE_OSMANYA = 122;
    public const BLOCK_CODE_CYPRIOT_SYLLABARY = 123;
    public const BLOCK_CODE_TAI_XUAN_JING_SYMBOLS = 124;
    public const BLOCK_CODE_VARIATION_SELECTORS_SUPPLEMENT = 125;
    public const BLOCK_CODE_ANCIENT_GREEK_MUSICAL_NOTATION = 126;
    public const BLOCK_CODE_ANCIENT_GREEK_NUMBERS = 127;
    public const BLOCK_CODE_ARABIC_SUPPLEMENT = 128;
    public const BLOCK_CODE_BUGINESE = 129;
    public const BLOCK_CODE_CJK_STROKES = 130;
    public const BLOCK_CODE_COMBINING_DIACRITICAL_MARKS_SUPPLEMENT = 131;
    public const BLOCK_CODE_COPTIC = 132;
    public const BLOCK_CODE_ETHIOPIC_EXTENDED = 133;
    public const BLOCK_CODE_ETHIOPIC_SUPPLEMENT = 134;
    public const BLOCK_CODE_GEORGIAN_SUPPLEMENT = 135;
    public const BLOCK_CODE_GLAGOLITIC = 136;
    public const BLOCK_CODE_KHAROSHTHI = 137;
    public const BLOCK_CODE_MODIFIER_TONE_LETTERS = 138;
    public const BLOCK_CODE_NEW_TAI_LUE = 139;
    public const BLOCK_CODE_OLD_PERSIAN = 140;
    public const BLOCK_CODE_PHONETIC_EXTENSIONS_SUPPLEMENT = 141;
    public const BLOCK_CODE_SUPPLEMENTAL_PUNCTUATION = 142;
    public const BLOCK_CODE_SYLOTI_NAGRI = 143;
    public const BLOCK_CODE_TIFINAGH = 144;
    public const BLOCK_CODE_VERTICAL_FORMS = 145;
    public const BLOCK_CODE_NKO = 146;
    public const BLOCK_CODE_BALINESE = 147;
    public const BLOCK_CODE_LATIN_EXTENDED_C = 148;
    public const BLOCK_CODE_LATIN_EXTENDED_D = 149;
    public const BLOCK_CODE_PHAGS_PA = 150;
    public const BLOCK_CODE_PHOENICIAN = 151;
    public const BLOCK_CODE_CUNEIFORM = 152;
    public const BLOCK_CODE_CUNEIFORM_NUMBERS_AND_PUNCTUATION = 153;
    public const BLOCK_CODE_COUNTING_ROD_NUMERALS = 154;
    public const BLOCK_CODE_SUNDANESE = 155;
    public const BLOCK_CODE_LEPCHA = 156;
    public const BLOCK_CODE_OL_CHIKI = 157;
    public const BLOCK_CODE_CYRILLIC_EXTENDED_A = 158;
    public const BLOCK_CODE_VAI = 159;
    public const BLOCK_CODE_CYRILLIC_EXTENDED_B = 160;
    public const BLOCK_CODE_SAURASHTRA = 161;
    public const BLOCK_CODE_KAYAH_LI = 162;
    public const BLOCK_CODE_REJANG = 163;
    public const BLOCK_CODE_CHAM = 164;
    public const BLOCK_CODE_ANCIENT_SYMBOLS = 165;
    public const BLOCK_CODE_PHAISTOS_DISC = 166;
    public const BLOCK_CODE_LYCIAN = 167;
    public const BLOCK_CODE_CARIAN = 168;
    public const BLOCK_CODE_LYDIAN = 169;
    public const BLOCK_CODE_MAHJONG_TILES = 170;
    public const BLOCK_CODE_DOMINO_TILES = 171;
    public const BLOCK_CODE_SAMARITAN = 172;
    public const BLOCK_CODE_UNIFIED_CANADIAN_ABORIGINAL_SYLLABICS_EXTENDED = 173;
    public const BLOCK_CODE_TAI_THAM = 174;
    public const BLOCK_CODE_VEDIC_EXTENSIONS = 175;
    public const BLOCK_CODE_LISU = 176;
    public const BLOCK_CODE_BAMUM = 177;
    public const BLOCK_CODE_COMMON_INDIC_NUMBER_FORMS = 178;
    public const BLOCK_CODE_DEVANAGARI_EXTENDED = 179;
    public const BLOCK_CODE_HANGUL_JAMO_EXTENDED_A = 180;
    public const BLOCK_CODE_JAVANESE = 181;
    public const BLOCK_CODE_MYANMAR_EXTENDED_A = 182;
    public const BLOCK_CODE_TAI_VIET = 183;
    public const BLOCK_CODE_MEETEI_MAYEK = 184;
    public const BLOCK_CODE_HANGUL_JAMO_EXTENDED_B = 185;
    public const BLOCK_CODE_IMPERIAL_ARAMAIC = 186;
    public const BLOCK_CODE_OLD_SOUTH_ARABIAN = 187;
    public const BLOCK_CODE_AVESTAN = 188;
    public const BLOCK_CODE_INSCRIPTIONAL_PARTHIAN = 189;
    public const BLOCK_CODE_INSCRIPTIONAL_PAHLAVI = 190;
    public const BLOCK_CODE_OLD_TURKIC = 191;
    public const BLOCK_CODE_RUMI_NUMERAL_SYMBOLS = 192;
    public const BLOCK_CODE_KAITHI = 193;
    public const BLOCK_CODE_EGYPTIAN_HIEROGLYPHS = 194;
    public const BLOCK_CODE_ENCLOSED_ALPHANUMERIC_SUPPLEMENT = 195;
    public const BLOCK_CODE_ENCLOSED_IDEOGRAPHIC_SUPPLEMENT = 196;
    public const BLOCK_CODE_CJK_UNIFIED_IDEOGRAPHS_EXTENSION_C = 197;
    public const BLOCK_CODE_MANDAIC = 198;
    public const BLOCK_CODE_BATAK = 199;
    public const BLOCK_CODE_ETHIOPIC_EXTENDED_A = 200;
    public const BLOCK_CODE_BRAHMI = 201;
    public const BLOCK_CODE_BAMUM_SUPPLEMENT = 202;
    public const BLOCK_CODE_KANA_SUPPLEMENT = 203;
    public const BLOCK_CODE_PLAYING_CARDS = 204;
    public const BLOCK_CODE_MISCELLANEOUS_SYMBOLS_AND_PICTOGRAPHS = 205;
    public const BLOCK_CODE_EMOTICONS = 206;
    public const BLOCK_CODE_TRANSPORT_AND_MAP_SYMBOLS = 207;
    public const BLOCK_CODE_ALCHEMICAL_SYMBOLS = 208;
    public const BLOCK_CODE_CJK_UNIFIED_IDEOGRAPHS_EXTENSION_D = 209;
    public const BLOCK_CODE_ARABIC_EXTENDED_A = 210;
    public const BLOCK_CODE_ARABIC_MATHEMATICAL_ALPHABETIC_SYMBOLS = 211;
    public const BLOCK_CODE_CHAKMA = 212;
    public const BLOCK_CODE_MEETEI_MAYEK_EXTENSIONS = 213;
    public const BLOCK_CODE_MEROITIC_CURSIVE = 214;
    public const BLOCK_CODE_MEROITIC_HIEROGLYPHS = 215;
    public const BLOCK_CODE_MIAO = 216;
    public const BLOCK_CODE_SHARADA = 217;
    public const BLOCK_CODE_SORA_SOMPENG = 218;
    public const BLOCK_CODE_SUNDANESE_SUPPLEMENT = 219;
    public const BLOCK_CODE_TAKRI = 220;
    public const BLOCK_CODE_BASSA_VAH = 221;
    public const BLOCK_CODE_CAUCASIAN_ALBANIAN = 222;
    public const BLOCK_CODE_COPTIC_EPACT_NUMBERS = 223;
    public const BLOCK_CODE_COMBINING_DIACRITICAL_MARKS_EXTENDED = 224;
    public const BLOCK_CODE_DUPLOYAN = 225;
    public const BLOCK_CODE_ELBASAN = 226;
    public const BLOCK_CODE_GEOMETRIC_SHAPES_EXTENDED = 227;
    public const BLOCK_CODE_GRANTHA = 228;
    public const BLOCK_CODE_KHOJKI = 229;
    public const BLOCK_CODE_KHUDAWADI = 230;
    public const BLOCK_CODE_LATIN_EXTENDED_E = 231;
    public const BLOCK_CODE_LINEAR_A = 232;
    public const BLOCK_CODE_MAHAJANI = 233;
    public const BLOCK_CODE_MANICHAEAN = 234;
    public const BLOCK_CODE_MENDE_KIKAKUI = 235;
    public const BLOCK_CODE_MODI = 236;
    public const BLOCK_CODE_MRO = 237;
    public const BLOCK_CODE_MYANMAR_EXTENDED_B = 238;
    public const BLOCK_CODE_NABATAEAN = 239;
    public const BLOCK_CODE_OLD_NORTH_ARABIAN = 240;
    public const BLOCK_CODE_OLD_PERMIC = 241;
    public const BLOCK_CODE_ORNAMENTAL_DINGBATS = 242;
    public const BLOCK_CODE_PAHAWH_HMONG = 243;
    public const BLOCK_CODE_PALMYRENE = 244;
    public const BLOCK_CODE_PAU_CIN_HAU = 245;
    public const BLOCK_CODE_PSALTER_PAHLAVI = 246;
    public const BLOCK_CODE_SHORTHAND_FORMAT_CONTROLS = 247;
    public const BLOCK_CODE_SIDDHAM = 248;
    public const BLOCK_CODE_SINHALA_ARCHAIC_NUMBERS = 249;
    public const BLOCK_CODE_SUPPLEMENTAL_ARROWS_C = 250;
    public const BLOCK_CODE_TIRHUTA = 251;
    public const BLOCK_CODE_WARANG_CITI = 252;
    public const BLOCK_CODE_COUNT = 329;
    public const BLOCK_CODE_INVALID_CODE = -1;
    public const BPT_NONE = 0;
    public const BPT_OPEN = 1;
    public const BPT_CLOSE = 2;
    public const BPT_COUNT = 3;
    public const EA_NEUTRAL = 0;
    public const EA_AMBIGUOUS = 1;
    public const EA_HALFWIDTH = 2;
    public const EA_FULLWIDTH = 3;
    public const EA_NARROW = 4;
    public const EA_WIDE = 5;
    public const EA_COUNT = 6;
    public const UNICODE_CHAR_NAME = 0;
    public const UNICODE_10_CHAR_NAME = 1;
    public const EXTENDED_CHAR_NAME = 2;
    public const CHAR_NAME_ALIAS = 3;
    public const CHAR_NAME_CHOICE_COUNT = 4;
    public const SHORT_PROPERTY_NAME = 0;
    public const LONG_PROPERTY_NAME = 1;
    public const PROPERTY_NAME_CHOICE_COUNT = 2;
    public const DT_NONE = 0;
    public const DT_CANONICAL = 1;
    public const DT_COMPAT = 2;
    public const DT_CIRCLE = 3;
    public const DT_FINAL = 4;
    public const DT_FONT = 5;
    public const DT_FRACTION = 6;
    public const DT_INITIAL = 7;
    public const DT_ISOLATED = 8;
    public const DT_MEDIAL = 9;
    public const DT_NARROW = 10;
    public const DT_NOBREAK = 11;
    public const DT_SMALL = 12;
    public const DT_SQUARE = 13;
    public const DT_SUB = 14;
    public const DT_SUPER = 15;
    public const DT_VERTICAL = 16;
    public const DT_WIDE = 17;
    public const DT_COUNT = 18;
    public const JT_NON_JOINING = 0;
    public const JT_JOIN_CAUSING = 1;
    public const JT_DUAL_JOINING = 2;
    public const JT_LEFT_JOINING = 3;
    public const JT_RIGHT_JOINING = 4;
    public const JT_TRANSPARENT = 5;
    public const JT_COUNT = 6;
    public const JG_NO_JOINING_GROUP = 0;
    public const JG_AIN = 1;
    public const JG_ALAPH = 2;
    public const JG_ALEF = 3;
    public const JG_BEH = 4;
    public const JG_BETH = 5;
    public const JG_DAL = 6;
    public const JG_DALATH_RISH = 7;
    public const JG_E = 8;
    public const JG_FEH = 9;
    public const JG_FINAL_SEMKATH = 10;
    public const JG_GAF = 11;
    public const JG_GAMAL = 12;
    public const JG_HAH = 13;
    public const JG_TEH_MARBUTA_GOAL = 14;
    public const JG_HAMZA_ON_HEH_GOAL = 14;
    public const JG_HE = 15;
    public const JG_HEH = 16;
    public const JG_HEH_GOAL = 17;
    public const JG_HETH = 18;
    public const JG_KAF = 19;
    public const JG_KAPH = 20;
    public const JG_KNOTTED_HEH = 21;
    public const JG_LAM = 22;
    public const JG_LAMADH = 23;
    public const JG_MEEM = 24;
    public const JG_MIM = 25;
    public const JG_NOON = 26;
    public const JG_NUN = 27;
    public const JG_PE = 28;
    public const JG_QAF = 29;
    public const JG_QAPH = 30;
    public const JG_REH = 31;
    public const JG_REVERSED_PE = 32;
    public const JG_SAD = 33;
    public const JG_SADHE = 34;
    public const JG_SEEN = 35;
    public const JG_SEMKATH = 36;
    public const JG_SHIN = 37;
    public const JG_SWASH_KAF = 38;
    public const JG_SYRIAC_WAW = 39;
    public const JG_TAH = 40;
    public const JG_TAW = 41;
    public const JG_TEH_MARBUTA = 42;
    public const JG_TETH = 43;
    public const JG_WAW = 44;
    public const JG_YEH = 45;
    public const JG_YEH_BARREE = 46;
    public const JG_YEH_WITH_TAIL = 47;
    public const JG_YUDH = 48;
    public const JG_YUDH_HE = 49;
    public const JG_ZAIN = 50;
    public const JG_FE = 51;
    public const JG_KHAPH = 52;
    public const JG_ZHAIN = 53;
    public const JG_BURUSHASKI_YEH_BARREE = 54;
    public const JG_FARSI_YEH = 55;
    public const JG_NYA = 56;
    public const JG_ROHINGYA_YEH = 57;
    public const JG_MANICHAEAN_ALEPH = 58;
    public const JG_MANICHAEAN_AYIN = 59;
    public const JG_MANICHAEAN_BETH = 60;
    public const JG_MANICHAEAN_DALETH = 61;
    public const JG_MANICHAEAN_DHAMEDH = 62;
    public const JG_MANICHAEAN_FIVE = 63;
    public const JG_MANICHAEAN_GIMEL = 64;
    public const JG_MANICHAEAN_HETH = 65;
    public const JG_MANICHAEAN_HUNDRED = 66;
    public const JG_MANICHAEAN_KAPH = 67;
    public const JG_MANICHAEAN_LAMEDH = 68;
    public const JG_MANICHAEAN_MEM = 69;
    public const JG_MANICHAEAN_NUN = 70;
    public const JG_MANICHAEAN_ONE = 71;
    public const JG_MANICHAEAN_PE = 72;
    public const JG_MANICHAEAN_QOPH = 73;
    public const JG_MANICHAEAN_RESH = 74;
    public const JG_MANICHAEAN_SADHE = 75;
    public const JG_MANICHAEAN_SAMEKH = 76;
    public const JG_MANICHAEAN_TAW = 77;
    public const JG_MANICHAEAN_TEN = 78;
    public const JG_MANICHAEAN_TETH = 79;
    public const JG_MANICHAEAN_THAMEDH = 80;
    public const JG_MANICHAEAN_TWENTY = 81;
    public const JG_MANICHAEAN_WAW = 82;
    public const JG_MANICHAEAN_YODH = 83;
    public const JG_MANICHAEAN_ZAYIN = 84;
    public const JG_STRAIGHT_WAW = 85;
    public const JG_COUNT = 104;
    public const GCB_OTHER = 0;
    public const GCB_CONTROL = 1;
    public const GCB_CR = 2;
    public const GCB_EXTEND = 3;
    public const GCB_L = 4;
    public const GCB_LF = 5;
    public const GCB_LV = 6;
    public const GCB_LVT = 7;
    public const GCB_T = 8;
    public const GCB_V = 9;
    public const GCB_SPACING_MARK = 10;
    public const GCB_PREPEND = 11;
    public const GCB_REGIONAL_INDICATOR = 12;
    public const GCB_COUNT = 18;
    public const WB_OTHER = 0;
    public const WB_ALETTER = 1;
    public const WB_FORMAT = 2;
    public const WB_KATAKANA = 3;
    public const WB_MIDLETTER = 4;
    public const WB_MIDNUM = 5;
    public const WB_NUMERIC = 6;
    public const WB_EXTENDNUMLET = 7;
    public const WB_CR = 8;
    public const WB_EXTEND = 9;
    public const WB_LF = 10;
    public const WB_MIDNUMLET = 11;
    public const WB_NEWLINE = 12;
    public const WB_REGIONAL_INDICATOR = 13;
    public const WB_HEBREW_LETTER = 14;
    public const WB_SINGLE_QUOTE = 15;
    public const WB_DOUBLE_QUOTE = 16;
    public const WB_COUNT = 23;
    public const SB_OTHER = 0;
    public const SB_ATERM = 1;
    public const SB_CLOSE = 2;
    public const SB_FORMAT = 3;
    public const SB_LOWER = 4;
    public const SB_NUMERIC = 5;
    public const SB_OLETTER = 6;
    public const SB_SEP = 7;
    public const SB_SP = 8;
    public const SB_STERM = 9;
    public const SB_UPPER = 10;
    public const SB_CR = 11;
    public const SB_EXTEND = 12;
    public const SB_LF = 13;
    public const SB_SCONTINUE = 14;
    public const SB_COUNT = 15;
    public const LB_UNKNOWN = 0;
    public const LB_AMBIGUOUS = 1;
    public const LB_ALPHABETIC = 2;
    public const LB_BREAK_BOTH = 3;
    public const LB_BREAK_AFTER = 4;
    public const LB_BREAK_BEFORE = 5;
    public const LB_MANDATORY_BREAK = 6;
    public const LB_CONTINGENT_BREAK = 7;
    public const LB_CLOSE_PUNCTUATION = 8;
    public const LB_COMBINING_MARK = 9;
    public const LB_CARRIAGE_RETURN = 10;
    public const LB_EXCLAMATION = 11;
    public const LB_GLUE = 12;
    public const LB_HYPHEN = 13;
    public const LB_IDEOGRAPHIC = 14;
    public const LB_INSEPARABLE = 15;
    public const LB_INSEPERABLE = 15;
    public const LB_INFIX_NUMERIC = 16;
    public const LB_LINE_FEED = 17;
    public const LB_NONSTARTER = 18;
    public const LB_NUMERIC = 19;
    public const LB_OPEN_PUNCTUATION = 20;
    public const LB_POSTFIX_NUMERIC = 21;
    public const LB_PREFIX_NUMERIC = 22;
    public const LB_QUOTATION = 23;
    public const LB_COMPLEX_CONTEXT = 24;
    public const LB_SURROGATE = 25;
    public const LB_SPACE = 26;
    public const LB_BREAK_SYMBOLS = 27;
    public const LB_ZWSPACE = 28;
    public const LB_NEXT_LINE = 29;
    public const LB_WORD_JOINER = 30;
    public const LB_H2 = 31;
    public const LB_H3 = 32;
    public const LB_JL = 33;
    public const LB_JT = 34;
    public const LB_JV = 35;
    public const LB_CLOSE_PARENTHESIS = 36;
    public const LB_CONDITIONAL_JAPANESE_STARTER = 37;
    public const LB_HEBREW_LETTER = 38;
    public const LB_REGIONAL_INDICATOR = 39;
    public const LB_COUNT = 48;
    public const NT_NONE = 0;
    public const NT_DECIMAL = 1;
    public const NT_DIGIT = 2;
    public const NT_NUMERIC = 3;
    public const NT_COUNT = 4;
    public const HST_NOT_APPLICABLE = 0;
    public const HST_LEADING_JAMO = 1;
    public const HST_VOWEL_JAMO = 2;
    public const HST_TRAILING_JAMO = 3;
    public const HST_LV_SYLLABLE = 4;
    public const HST_LVT_SYLLABLE = 5;
    public const HST_COUNT = 6;
    public const FOLD_CASE_DEFAULT = 0;
    public const FOLD_CASE_EXCLUDE_SPECIAL_I = 1;

    private static function cp(int|string $c): ?int
    {
        if (is_int($c)) {
            return $c >= 0 && $c <= 0x10FFFF ? $c : null;
        }
        $cps = __IntlText::cps($c);
        if ($cps === null || count($cps) !== 1) {
            return null;
        }
        return $cps[0];
    }

    private static function prop(int|string $c): ?int
    {
        $cp = self::cp($c);
        return $cp === null ? null : __uni_prop($cp);
    }

    private static function gc(int|string $c): ?int
    {
        $p = self::prop($c);
        return $p === null ? null : $p & 31;
    }

    public static function chr(int|string $codepoint): ?string
    {
        $cp = self::cp($codepoint);
        return $cp === null ? null : __IntlText::chr($cp);
    }

    public static function ord(int|string $character): ?int
    {
        return self::cp($character);
    }

    public static function charType(int|string $codepoint): ?int
    {
        return self::gc($codepoint);
    }

    private static function inCats(int|string $c, array $cats): ?bool
    {
        $g = self::gc($c);
        return $g === null ? null : in_array($g, $cats, true);
    }

    public static function isalpha(int|string $codepoint): ?bool
    {
        return self::inCats($codepoint, [1, 2, 3, 4, 5]);
    }

    public static function isdigit(int|string $codepoint): ?bool
    {
        return self::inCats($codepoint, [9]);
    }

    public static function isalnum(int|string $codepoint): ?bool
    {
        return self::inCats($codepoint, [1, 2, 3, 4, 5, 9]);
    }

    public static function isupper(int|string $codepoint): ?bool
    {
        return self::inCats($codepoint, [1]);
    }

    public static function islower(int|string $codepoint): ?bool
    {
        return self::inCats($codepoint, [2]);
    }

    public static function istitle(int|string $codepoint): ?bool
    {
        return self::inCats($codepoint, [3]);
    }

    public static function ispunct(int|string $codepoint): ?bool
    {
        return self::inCats($codepoint, [19, 20, 21, 22, 23, 28, 29]);
    }

    public static function iscntrl(int|string $codepoint): ?bool
    {
        return self::inCats($codepoint, [15, 13, 14]);
    }

    public static function isdefined(int|string $codepoint): ?bool
    {
        $g = self::gc($codepoint);
        return $g === null ? null : $g !== 0;
    }

    public static function isbase(int|string $codepoint): ?bool
    {
        return self::inCats($codepoint, [1, 2, 3, 4, 5, 9, 10, 11, 8, 7]);
    }

    public static function isspace(int|string $codepoint): ?bool
    {
        $cp = self::cp($codepoint);
        if ($cp === null) {
            return null;
        }
        $g = __uni_prop($cp) & 31;
        if ($g === 12 || $g === 13 || $g === 14) {
            return true;
        }
        return ($cp >= 9 && $cp <= 13) || ($cp >= 0x1C && $cp <= 0x1F);
    }

    public static function isWhitespace(int|string $codepoint): ?bool
    {
        $cp = self::cp($codepoint);
        if ($cp === null) {
            return null;
        }
        $g = __uni_prop($cp) & 31;
        if (($g === 12 || $g === 13 || $g === 14) && $cp !== 0xA0 && $cp !== 0x2007 && $cp !== 0x202F) {
            return true;
        }
        return ($cp >= 9 && $cp <= 13) || ($cp >= 0x1C && $cp <= 0x1F);
    }

    public static function isUWhiteSpace(int|string $codepoint): ?bool
    {
        $cp = self::cp($codepoint);
        if ($cp === null) {
            return null;
        }
        $g = __uni_prop($cp) & 31;
        return $g === 12 || $g === 13 || $g === 14 || ($cp >= 9 && $cp <= 13) || $cp === 0x85;
    }

    public static function isJavaSpaceChar(int|string $codepoint): ?bool
    {
        return self::inCats($codepoint, [12, 13, 14]);
    }

    public static function isblank(int|string $codepoint): ?bool
    {
        $cp = self::cp($codepoint);
        if ($cp === null) {
            return null;
        }
        return $cp === 9 || (__uni_prop($cp) & 31) === 12;
    }

    public static function isISOControl(int|string $codepoint): ?bool
    {
        $cp = self::cp($codepoint);
        return $cp === null ? null : ($cp <= 0x1F || ($cp >= 0x7F && $cp <= 0x9F));
    }

    public static function isprint(int|string $codepoint): ?bool
    {
        $g = self::gc($codepoint);
        return $g === null ? null : !in_array($g, [0, 15, 16, 17, 18], true);
    }

    public static function isgraph(int|string $codepoint): ?bool
    {
        $g = self::gc($codepoint);
        return $g === null ? null : !in_array($g, [15, 16, 0, 18, 12, 13, 14], true);
    }

    public static function isxdigit(int|string $codepoint): ?bool
    {
        $cp = self::cp($codepoint);
        if ($cp === null) {
            return null;
        }
        if (($cp >= 0x30 && $cp <= 0x39) || ($cp >= 0x41 && $cp <= 0x46) || ($cp >= 0x61 && $cp <= 0x66)
            || ($cp >= 0xFF10 && $cp <= 0xFF19) || ($cp >= 0xFF21 && $cp <= 0xFF26) || ($cp >= 0xFF41 && $cp <= 0xFF46)) {
            return true;
        }
        return (__uni_prop($cp) & 31) === 9;
    }

    public static function isUUppercase(int|string $codepoint): ?bool
    {
        return self::isupper($codepoint);
    }

    public static function isULowercase(int|string $codepoint): ?bool
    {
        return self::islower($codepoint);
    }

    public static function isUAlphabetic(int|string $codepoint): ?bool
    {
        return self::inCats($codepoint, [1, 2, 3, 4, 5, 10]);
    }

    public static function isIDStart(int|string $codepoint): ?bool
    {
        return self::inCats($codepoint, [1, 2, 3, 4, 5, 10]);
    }

    public static function isIDPart(int|string $codepoint): ?bool
    {
        return self::inCats($codepoint, [1, 2, 3, 4, 5, 10, 6, 8, 9, 22]);
    }

    public static function isJavaIDStart(int|string $codepoint): ?bool
    {
        return self::inCats($codepoint, [1, 2, 3, 4, 5, 10, 25, 22]);
    }

    public static function isJavaIDPart(int|string $codepoint): ?bool
    {
        $cp = self::cp($codepoint);
        if ($cp === null) {
            return null;
        }
        $g = __uni_prop($cp) & 31;
        return in_array($g, [1, 2, 3, 4, 5, 10, 25, 22, 9, 6, 8], true) || ($cp <= 8 || ($cp >= 0xE && $cp <= 0x1B) || ($cp >= 0x7F && $cp <= 0x9F) || $g === 16);
    }

    public static function isIDIgnorable(int|string $codepoint): ?bool
    {
        $cp = self::cp($codepoint);
        if ($cp === null) {
            return null;
        }
        return ($cp <= 8 || ($cp >= 0xE && $cp <= 0x1B) || ($cp >= 0x7F && $cp <= 0x9F)) || (__uni_prop($cp) & 31) === 16;
    }

    public static function isMirrored(int|string $codepoint): ?bool
    {
        $cp = self::cp($codepoint);
        return $cp === null ? null : in_array($cp, [0x28, 0x29, 0x3C, 0x3E, 0x5B, 0x5D, 0x7B, 0x7D, 0xAB, 0xBB, 0x2039, 0x203A, 0x2045, 0x2046, 0x207D, 0x207E, 0x208D, 0x208E, 0x2208, 0x2209, 0x220A, 0x220B, 0x220C, 0x220D, 0x2264, 0x2265, 0x3008, 0x3009, 0x300A, 0x300B, 0x300C, 0x300D, 0x300E, 0x300F, 0x3010, 0x3011], true);
    }

    private static function map(int|string $c, int $kind): int|string|null
    {
        $cp = self::cp($c);
        if ($cp === null) {
            return null;
        }
        $m = __uni_map($cp, $kind);
        return is_string($c) ? __IntlText::chr($m) : $m;
    }

    public static function tolower(int|string $codepoint): int|string|null
    {
        return self::map($codepoint, 0);
    }

    public static function toupper(int|string $codepoint): int|string|null
    {
        return self::map($codepoint, 1);
    }

    public static function totitle(int|string $codepoint): int|string|null
    {
        return self::map($codepoint, 2);
    }

    public static function foldCase(int|string $codepoint, int $options = self::FOLD_CASE_DEFAULT): int|string|null
    {
        $cp = self::cp($codepoint);
        if ($cp === null) {
            return null;
        }
        $m = __uni_map($cp, 0);
        if ($m === $cp && $cp !== 0x131) {
            $u = __uni_map($cp, 1);
            if ($u !== $cp) {
                $m = __uni_map($u, 0);
            }
        }
        if ($cp === 0x130 && $options === self::FOLD_CASE_DEFAULT) {
            $m = 0x130;
        }
        return is_string($codepoint) ? __IntlText::chr($m) : $m;
    }

    public static function charDigitValue(int|string $codepoint): ?int
    {
        $cp = self::cp($codepoint);
        if ($cp === null) {
            return null;
        }
        if ((__uni_prop($cp) & 31) !== 9) {
            return -1;
        }
        // decimal digits come in runs of ten starting at zero
        $z = $cp;
        while ($z > 0 && (__uni_prop($z - 1) & 31) === 9 && ($cp - $z) < 9) {
            $z--;
        }
        return ($cp - $z) % 10;
    }

    public static function digit(int|string $codepoint, int $base = 10): int|false|null
    {
        $cp = self::cp($codepoint);
        if ($cp === null) {
            return null;
        }
        $v = self::charDigitValue($cp);
        if ($v < 0) {
            if ($cp >= 0x61 && $cp <= 0x7A) {
                $v = $cp - 0x61 + 10;
            } elseif ($cp >= 0x41 && $cp <= 0x5A) {
                $v = $cp - 0x41 + 10;
            } elseif ($cp >= 0xFF41 && $cp <= 0xFF5A) {
                $v = $cp - 0xFF41 + 10;
            } elseif ($cp >= 0xFF21 && $cp <= 0xFF3A) {
                $v = $cp - 0xFF21 + 10;
            }
        }
        if ($base < 2 || $base > 36) {
            throw new ValueError('IntlChar::digit(): Argument #2 ($base) must be between 2 and 36 (inclusive)');
        }
        return $v >= 0 && $v < $base ? $v : false;
    }

    public static function forDigit(int $digit, int $base = 10): int
    {
        if ($digit < 0 || $digit >= $base || $base < 2 || $base > 36) {
            return 0;
        }
        return $digit < 10 ? 0x30 + $digit : 0x61 + $digit - 10;
    }

    public static function getNumericValue(int|string $codepoint): ?float
    {
        $cp = self::cp($codepoint);
        if ($cp === null) {
            return null;
        }
        $v = self::charDigitValue($cp);
        return $v >= 0 ? (float)$v : self::NO_NUMERIC_VALUE;
    }

    public static function getCombiningClass(int|string $codepoint): ?int
    {
        $p = self::prop($codepoint);
        return $p === null ? null : $p >> 11;
    }

    public static function getUnicodeVersion(): array
    {
        return [15, 1, 0, 0];
    }

    public static function getIntPropertyValue(int|string $codepoint, int $property): ?int
    {
        $p = self::prop($codepoint);
        if ($p === null) {
            return null;
        }
        return match ($property) {
            self::PROPERTY_GENERAL_CATEGORY => $p & 31,
            self::PROPERTY_GRAPHEME_CLUSTER_BREAK => $p >> 5 & 31,
            self::PROPERTY_CANONICAL_COMBINING_CLASS => $p >> 11,
            default => 0,
        };
    }

    public static function hasBinaryProperty(int|string $codepoint, int $property): ?bool
    {
        $cp = self::cp($codepoint);
        if ($cp === null) {
            return null;
        }
        return match ($property) {
            self::PROPERTY_ALPHABETIC => self::isUAlphabetic($cp),
            self::PROPERTY_LOWERCASE => self::islower($cp),
            self::PROPERTY_UPPERCASE => self::isupper($cp),
            self::PROPERTY_WHITE_SPACE => self::isUWhiteSpace($cp),
            64 => ((__uni_prop($cp) >> 10) & 1) === 1,
            default => false,
        };
    }
}

// ---- IDNA (UTS #46, punycode RFC 3492) ---------------------------------------------------------------------------

final class __IntlIdn
{
    private const BASE = 36;
    private const TMIN = 1;
    private const TMAX = 26;
    private const SKEW = 38;
    private const DAMP = 700;
    private const INITIAL_BIAS = 72;
    private const INITIAL_N = 128;

    private static function adapt(int $delta, int $numPoints, bool $first): int
    {
        $delta = $first ? intdiv($delta, self::DAMP) : intdiv($delta, 2);
        $delta += intdiv($delta, $numPoints);
        $k = 0;
        while ($delta > intdiv((self::BASE - self::TMIN) * self::TMAX, 2)) {
            $delta = intdiv($delta, self::BASE - self::TMIN);
            $k += self::BASE;
        }
        return $k + intdiv((self::BASE - self::TMIN + 1) * $delta, $delta + self::SKEW);
    }

    private static function digit(int $d): string
    {
        return chr($d < 26 ? 0x61 + $d : 0x30 + $d - 26);
    }

    public static function encode(array $cps): ?string
    {
        $out = '';
        foreach ($cps as $c) {
            if ($c < 0x80) {
                $out .= chr($c);
            }
        }
        $b = $h = strlen($out);
        if ($b > 0) {
            $out .= '-';
        }
        $n = self::INITIAL_N;
        $delta = 0;
        $bias = self::INITIAL_BIAS;
        $total = count($cps);
        while ($h < $total) {
            $m = PHP_INT_MAX;
            foreach ($cps as $c) {
                if ($c >= $n && $c < $m) {
                    $m = $c;
                }
            }
            $delta += ($m - $n) * ($h + 1);
            $n = $m;
            foreach ($cps as $c) {
                if ($c < $n) {
                    $delta++;
                }
                if ($c === $n) {
                    $q = $delta;
                    for ($k = self::BASE; ; $k += self::BASE) {
                        $t = $k <= $bias ? self::TMIN : ($k >= $bias + self::TMAX ? self::TMAX : $k - $bias);
                        if ($q < $t) {
                            break;
                        }
                        $out .= self::digit($t + ($q - $t) % (self::BASE - $t));
                        $q = intdiv($q - $t, self::BASE - $t);
                    }
                    $out .= self::digit($q);
                    $bias = self::adapt($delta, $h + 1, $h === $b);
                    $delta = 0;
                    $h++;
                }
            }
            $delta++;
            $n++;
        }
        return $out;
    }

    public static function decode(string $s): ?array
    {
        $out = [];
        $pos = strrpos($s, '-');
        $b = $pos === false ? 0 : $pos;
        for ($j = 0; $j < $b; $j++) {
            if (ord($s[$j]) >= 0x80) {
                return null;
            }
            $out[] = ord($s[$j]);
        }
        $n = self::INITIAL_N;
        $i = 0;
        $bias = self::INITIAL_BIAS;
        $len = strlen($s);
        for ($in = $b > 0 ? $b + 1 : 0; $in < $len;) {
            $oldi = $i;
            $w = 1;
            for ($k = self::BASE; ; $k += self::BASE) {
                if ($in >= $len) {
                    return null;
                }
                $c = ord($s[$in++]);
                $digit = $c - 48 < 10 ? $c - 22 : ($c - 65 < 26 ? $c - 65 : ($c - 97 < 26 ? $c - 97 : self::BASE));
                if ($digit >= self::BASE) {
                    return null;
                }
                $i += $digit * $w;
                $t = $k <= $bias ? self::TMIN : ($k >= $bias + self::TMAX ? self::TMAX : $k - $bias);
                if ($digit < $t) {
                    break;
                }
                $w *= self::BASE - $t;
            }
            $count = count($out) + 1;
            $bias = self::adapt($i - $oldi, $count, $oldi === 0);
            $n += intdiv($i, $count);
            $i %= $count;
            array_splice($out, $i, 0, [$n]);
            $i++;
        }
        return $out;
    }

    /** UTS #46 mapping (approximation: full case folding + NFKC; transitional: ß, ς, ZWJ, ZWNJ) */
    public static function map(string $s, bool $transitional): ?string
    {
        if (!mb_check_encoding($s, 'UTF-8')) {
            return null;
        }
        $s = str_replace(["\u{3002}", "\u{FF0E}", "\u{FF61}"], '.', $s);
        // the deviation characters: mapped (transitional) or kept (nontransitional, protected from case folding)
        $dev = ["\u{DF}", "\u{3C2}", "\u{200C}", "\u{200D}"];
        $keep = ["\u{E000}", "\u{E001}", "\u{E002}", "\u{E003}"];
        $s = $transitional ? str_replace($dev, ['ss', "\u{3C3}", '', ''], $s) : str_replace($dev, $keep, $s);
        $s = __uni_norm(__uni_case(__uni_norm($s, 3), 3), 3);
        if (!$transitional) {
            $s = str_replace($keep, $dev, $s);
        }
        return str_replace(["\u{AD}"], '', $s);
    }

    public static function process(string $domain, int $flags, bool $toAscii, &$info): string|false
    {
        $transitional = $toAscii ? !($flags & IDNA_NONTRANSITIONAL_TO_ASCII) : !($flags & IDNA_NONTRANSITIONAL_TO_UNICODE);
        $errors = 0;
        $mapped = self::map($domain, $transitional);
        $mappedNt = self::map($domain, false);
        if ($mapped === null) {
            $info = ['result' => '', 'isTransitionalDifferent' => false, 'errors' => IDNA_ERROR_DISALLOWED];
            return false;
        }
        $labels = explode('.', $mapped);
        $out = [];
        $last = count($labels) - 1;
        foreach ($labels as $k => $label) {
            if ($label === '') {
                if ($k !== $last || $k === 0) {
                    $errors |= IDNA_ERROR_EMPTY_LABEL;
                }
                $out[] = '';
                continue;
            }
            $u = $label;
            if (str_starts_with($label, 'xn--')) {
                $dec = self::decode(substr($label, 4));
                if ($dec === null) {
                    $errors |= IDNA_ERROR_PUNYCODE;
                } else {
                    $u = implode('', array_map([__IntlText::class, 'chr'], $dec));
                    if (__uni_norm($u, 2) !== $u) {
                        $errors |= IDNA_ERROR_INVALID_ACE_LABEL;
                    }
                }
            }
            if (str_starts_with($u, '-')) {
                $errors |= IDNA_ERROR_LEADING_HYPHEN;
            }
            if (str_ends_with($u, '-')) {
                $errors |= IDNA_ERROR_TRAILING_HYPHEN;
            }
            if (strlen($u) >= 4 && substr($u, 2, 2) === '--' && !str_starts_with($label, 'xn--')) {
                $errors |= IDNA_ERROR_HYPHEN_3_4;
            }
            if (($flags & IDNA_USE_STD3_RULES) && preg_match('/[\x00-\x2C\x2E\x2F\x3A-\x40\x5B-\x60\x7B-\x7F]/', $u)) {
                $errors |= IDNA_ERROR_DISALLOWED;
            }
            $cps = __IntlText::cps($u);
            if ($cps && (__uni_prop($cps[0]) & 31) >= 6 && (__uni_prop($cps[0]) & 31) <= 8) {
                $errors |= IDNA_ERROR_LEADING_COMBINING_MARK;
            }
            if ($toAscii) {
                $a = preg_match('/[\x80-\xff]/', $u) ? 'xn--' . self::encode($cps ?? []) : $u;
                if (strlen($a) > 63) {
                    $errors |= IDNA_ERROR_LABEL_TOO_LONG;
                }
                $out[] = $a;
            } else {
                $out[] = $u;
            }
        }
        $result = implode('.', $out);
        if ($toAscii && strlen(rtrim($result, '.')) > 253) {
            $errors |= IDNA_ERROR_DOMAIN_NAME_TOO_LONG;
        }
        $info = ['result' => $result, 'isTransitionalDifferent' => $mapped !== $mappedNt, 'errors' => $errors];
        return $errors ? false : $result;
    }
}

function idn_to_ascii(string $domain, int $flags = IDNA_DEFAULT, int $variant = INTL_IDNA_VARIANT_UTS46, &$idna_info = null): string|false
{
    if ($domain === '') {
        throw new ValueError('idn_to_ascii(): Argument #1 ($domain) must not be empty');
    }
    return __IntlIdn::process($domain, $flags, true, $idna_info);
}

function idn_to_utf8(string $domain, int $flags = IDNA_DEFAULT, int $variant = INTL_IDNA_VARIANT_UTS46, &$idna_info = null): string|false
{
    if ($domain === '') {
        throw new ValueError('idn_to_utf8(): Argument #1 ($domain) must not be empty');
    }
    return __IntlIdn::process($domain, $flags, false, $idna_info);
}

/**
 * PHP 8.5: Levenshtein distance counted in graphemes. Two graphemes are equal when they are canonically equivalent
 * (PHP compares them with a root-locale collator at tertiary strength; $locale is accepted and ignored).
 */
function grapheme_levenshtein(string $string1, string $string2, int $insertion_cost = 1, int $replacement_cost = 1, int $deletion_cost = 1, string $locale = ''): int|false
{
    $names = [3 => 'insertion_cost', 4 => 'replacement_cost', 5 => 'deletion_cost'];
    foreach ([3 => $insertion_cost, 4 => $replacement_cost, 5 => $deletion_cost] as $n => $c) {
        if ($c <= 0 || $c > 1073741823) {
            throw new ValueError("grapheme_levenshtein(): Argument #$n (\${$names[$n]}) must be greater than 0 and less than or equal to 1073741823");
        }
    }
    if (strlen($string1) < strlen($string2) && $insertion_cost === $replacement_cost && $replacement_cost === $deletion_cost) {
        [$string1, $string2] = [$string2, $string1];
    }
    $g1 = $string1 === '' ? [] : __IntlText::graphemes($string1);
    $g2 = $string2 === '' ? [] : __IntlText::graphemes($string2);
    if ($g1 === null || $g2 === null) {
        __Intl::error(1, 'Error converting input string to UTF-16');
        return false;
    }
    $n2 = count($g2);
    if ($g1 === []) {
        return $n2 * $insertion_cost;
    }
    if ($n2 === 0) {
        return count($g1) * $deletion_cost;
    }
    $g2n = [];
    foreach ($g2 as $g) {
        $g2n[] = __IntlText::ascii($g) ? $g : (string)normalizer_normalize($g, Normalizer::FORM_D);
    }
    $p1 = [];
    for ($i = 0; $i <= $n2; $i++) {
        $p1[$i] = $i * $insertion_cost;
    }
    foreach ($g1 as $a) {
        $a = __IntlText::ascii($a) ? $a : (string)normalizer_normalize($a, Normalizer::FORM_D);
        $p2 = [$p1[0] + $deletion_cost];
        for ($i = 0; $i < $n2; $i++) {
            $c0 = $p1[$i] + ($a === $g2n[$i] ? 0 : $replacement_cost);
            $c1 = $p1[$i + 1] + $deletion_cost;
            $c2 = $p2[$i] + $insertion_cost;
            $p2[$i + 1] = min($c0, $c1, $c2);
        }
        $p1 = $p2;
    }
    return $p1[$n2];
}

/** PHP 8.6: the string with its graphemes in reverse order (combining marks and emoji sequences stay intact) */
function grapheme_strrev(string $string): string|false
{
    if ($string === '' || __IntlText::ascii($string)) {
        return strrev($string);
    }
    $g = __IntlText::graphemes($string);
    if ($g === null) {
        __Intl::error(1, 'Error opening UTF-8 text');
        return false;
    }
    return implode('', array_reverse($g));
}
