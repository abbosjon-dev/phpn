<?php
// The less common mbstring functions written in PHP over the runtime's encoding engine (runtime/mbstring.c): the
// mb_ereg* family (Oniguruma's Ruby syntax run as PCRE in UTF-8 mode), mb_convert_variables(),
// mb_encode_mimeheader() / mb_decode_mimeheader(), mb_convert_kana(), mb_language(), mb_http_input() /
// mb_http_output(), mb_parse_str(), mb_get_info() and mb_send_mail(). Added to a program (module 'mbstring' in
// src/Driver.php) when its source mentions them.

final class __PhpnMbRe
{
    /** the regex encoding names mb_regex_encoding() accepts, by upper-case alias => canonical name */
    private const ENC = [
        'EUC-JP' => 'EUC-JP', 'EUCJP' => 'EUC-JP', 'X-EUC-JP' => 'EUC-JP', 'UJIS' => 'EUC-JP', 'EUCJP-WIN' => 'EUC-JP',
        'UTF-8' => 'UTF-8', 'UTF8' => 'UTF-8', 'UTF-16' => 'UTF-16', 'UTF-16BE' => 'UTF-16', 'UTF-16LE' => 'UTF-16LE',
        'UCS-4' => 'UCS-4', 'UTF-32' => 'UCS-4', 'UTF-32BE' => 'UCS-4', 'UCS-4LE' => 'UCS-4LE', 'UTF-32LE' => 'UCS-4LE',
        'SJIS' => 'SJIS', 'CP932' => 'SJIS', 'MS932' => 'SJIS', 'SHIFT_JIS' => 'SJIS', 'SJIS-WIN' => 'SJIS',
        'WINDOWS-31J' => 'SJIS', 'BIG5' => 'BIG5', 'BIG-5' => 'BIG5', 'BIGFIVE' => 'BIG5', 'CN-BIG5' => 'BIG5',
        'BIG-FIVE' => 'BIG5', 'EUC-CN' => 'EUC-CN', 'EUCCN' => 'EUC-CN', 'EUC_CN' => 'EUC-CN', 'GB-2312' => 'EUC-CN',
        'GB2312' => 'EUC-CN', 'EUC-TW' => 'EUC-TW', 'EUCTW' => 'EUC-TW', 'EUC_TW' => 'EUC-TW', 'EUC-KR' => 'EUC-KR',
        'EUCKR' => 'EUC-KR', 'EUC_KR' => 'EUC-KR', 'KOI8R' => 'KOI8R', 'KOI8-R' => 'KOI8R', 'KOI-8R' => 'KOI8R',
        'ASCII' => 'ASCII', 'US-ASCII' => 'ASCII', 'US_ASCII' => 'ASCII', 'ISO646' => 'ASCII',
    ];
    public static string $enc = 'UTF-8';
    /** Oniguruma options: i x m(ultiline: dot matches newline) s(ingleline: ^ $ anchor the string) l n */
    public static string $opts = 'ms';
    public static string $syntax = 'r';
    public static ?string $searchStr = null;
    public static int $searchPos = 0;
    /** @var array{0: string, 1: string}|null the search pattern: [PCRE regex, original pattern] */
    public static ?array $searchRe = null;
    public static ?array $searchRegs = null;

    public static function setEncoding(string $name): bool
    {
        $u = strtoupper($name);
        if (isset(self::ENC[$u])) {
            self::$enc = self::ENC[$u];
            return true;
        }
        if (preg_match('/^ISO[-_]?8859-([1-9]|1[0-6])$/', $u, $m) && $m[1] !== '12') {
            self::$enc = 'ISO-8859-' . $m[1];
            return true;
        }
        return false;
    }

    private static function pcreEnc(): string
    {
        return self::$enc === 'UCS-4' ? 'UTF-32BE' : (self::$enc === 'UCS-4LE' ? 'UTF-32LE' : (self::$enc === 'UTF-16' ? 'UTF-16BE' : (self::$enc === 'KOI8R' ? 'KOI8-R' : self::$enc)));
    }

    public static function utf8(): bool
    {
        return self::$enc === 'UTF-8' || self::$enc === 'ASCII';
    }

    public static function valid(string $s): bool
    {
        return mb_check_encoding($s, self::pcreEnc());
    }

    /** a string of the regex encoding in UTF-8 */
    public static function in(string $s): string
    {
        return self::utf8() ? $s : mb_convert_encoding($s, 'UTF-8', self::pcreEnc());
    }

    /** a UTF-8 string back in the regex encoding */
    public static function out(string $s): string
    {
        return self::utf8() ? $s : mb_convert_encoding($s, self::pcreEnc(), 'UTF-8');
    }

    /** @return array{0: string, 1: string}|null parsed option string: [options, syntax], or null after the ValueError */
    public static function parseOptions(string $o, bool $throw = true): ?array
    {
        $opt = '';
        $syn = 'r';
        $n = strlen($o);
        for ($i = 0; $i < $n; $i++) {
            $c = $o[$i];
            if (str_contains('ixmsln', $c)) {
                $opt .= $c;
            } elseif ($c === 'p') {
                $opt .= 'ms';
            } elseif (str_contains('jugcrzbd', $c)) {
                $syn = $c;
            } elseif ($throw) {
                throw new ValueError('Option "' . $c . '" is not supported');
            }
        }
        return [$opt, $syn];
    }

    public static function optionString(string $opt, string $syn): string
    {
        $r = '';
        if (str_contains($opt, 'i')) {
            $r .= 'i';
        }
        if (str_contains($opt, 'x')) {
            $r .= 'x';
        }
        $m = str_contains($opt, 'm');
        $s = str_contains($opt, 's');
        $r .= $m && $s ? 'p' : ($m ? 'm' : '') . ($s ? 's' : '');
        if (str_contains($opt, 'l')) {
            $r .= 'l';
        }
        if (str_contains($opt, 'n')) {
            $r .= 'n';
        }
        return $r . $syn;
    }

    /** the PCRE regex for an Oniguruma pattern (already in UTF-8), or null after the compile warning */
    public static function compile(string $fn, string $pattern, string $opt, string $syn): ?string
    {
        if (!self::valid($pattern)) {
            __warn_caller($fn . '(): Pattern is not valid under ' . self::$enc . ' encoding');
            return null;
        }
        $p = self::in($pattern);
        $out = '';
        $n = strlen($p);
        $named = (bool)preg_match('/\(\?(<[A-Za-z_]|P<|\')/', $p);
        $class = 0;
        for ($i = 0; $i < $n; $i++) {
            $c = $p[$i];
            if ($c === '\\' && $i + 1 < $n) {
                $d = $p[$i + 1];
                $i++;
                if ($d === 'h' && $class === 0) {
                    $out .= '[0-9a-fA-F]';
                } elseif ($d === 'H' && $class === 0) {
                    $out .= '[^0-9a-fA-F]';
                } elseif ($d === 'h') {
                    $out .= '0-9a-fA-F';
                } elseif ($d === '/') {
                    $out .= '\\/';
                } else {
                    $out .= '\\' . $d;
                }
                continue;
            }
            if ($c === '[') {
                $class++;
                $out .= $c;
                if ($i + 1 < $n && $p[$i + 1] === '^') {
                    $out .= '^';
                    $i++;
                }
                if ($i + 1 < $n && $p[$i + 1] === ']') {
                    $out .= '\\]';
                    $i++;
                }
                continue;
            }
            if ($c === ']' && $class > 0) {
                $class--;
            } elseif ($c === '/') {
                $out .= '\\/';
                continue;
            } elseif ($c === '(' && $named && $class === 0 && ($i + 1 >= $n || $p[$i + 1] !== '?')) {
                $out .= '(?:';
                continue;
            }
            $out .= $c;
        }
        $f = 'u';
        if (str_contains($opt, 'i')) {
            $f .= 'i';
        }
        if (str_contains($opt, 'x')) {
            $f .= 'x';
        }
        if (str_contains($opt, 'm')) {
            $f .= 's';
        }
        if (!str_contains($opt, 's') && !in_array($syn, ['z', 'j'], true)) {
            $f .= 'm';
        }
        $re = '/' . $out . '/' . $f;
        if (@preg_match($re, '') === false) {
            __warn_caller($fn . '(): mbregex compile err: ' . self::compileError($p));
            return null;
        }
        return $re;
    }

    private static function compileError(string $p): string
    {
        if (preg_match('/\\\\k<?$/', $p) || str_contains($p, '\\k<>')) {
            return 'invalid backref number/name';
        }
        $depth = 0;
        $n = strlen($p);
        for ($i = 0; $i < $n; $i++) {
            if ($p[$i] === '\\') {
                $i++;
            } elseif ($p[$i] === '(') {
                $depth++;
            } elseif ($p[$i] === ')') {
                if (--$depth < 0) {
                    return 'unmatched close parenthesis';
                }
            }
        }
        if ($depth > 0) {
            return 'end pattern with unmatched parenthesis';
        }
        if (preg_match('/^[*+?{]/', $p) || preg_match('/[(|][*+?]/', $p)) {
            return 'target of repeat operator is not specified';
        }
        if (substr_count($p, '[') > substr_count($p, ']')) {
            return 'premature end of char-class';
        }
        return 'invalid pattern';
    }

    /**
     * runs a compiled regex on a UTF-8 subject from a byte offset
     * @return array<int|string, array{0: ?string, 1: int}>|null the groups (Oniguruma numbering), or null
     */
    public static function exec(string $re, string $s, int $pos, bool $anchored = false): ?array
    {
        if ($anchored) {
            $re .= 'A';
        }
        $r = @preg_match($re, $s, $m, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL, $pos);
        return $r ? $m : null;
    }

    /** the result array of mb_ereg() / mb_ereg_search_regs(): numbered groups, then the named ones */
    public static function groups(array $m, bool $emptyIsFalse): array
    {
        $num = [];
        $names = [];
        foreach ($m as $k => $g) {
            $v = $g[0] === null || ($emptyIsFalse && $g[0] === '') ? false : self::out($g[0]);
            if (is_int($k)) {
                $num[$k] = $v;
            } else {
                $names[$k] = $v;
            }
        }
        return $num + $names;
    }

    /** the subject offset in the regex encoding for a byte offset in its UTF-8 form */
    public static function outPos(string $u, int $pos): int
    {
        return self::utf8() ? $pos : strlen(self::out(substr($u, 0, $pos)));
    }

    public static function inPos(string $s, int $pos): int
    {
        return self::utf8() ? $pos : strlen(self::in(substr($s, 0, $pos)));
    }

    /** the regex and options to use from an optional option string */
    public static function opts(?string $options, bool $throw = true): array
    {
        if ($options === null) {
            return [self::$opts, self::$syntax];
        }
        return self::parseOptions($options, $throw);
    }

    public static function substitute(string $rep, array $m, bool $hasNamed): string
    {
        $out = '';
        $n = strlen($rep);
        for ($i = 0; $i < $n; $i++) {
            $c = $rep[$i];
            if ($c !== '\\' || $i + 1 >= $n) {
                $out .= $c;
                continue;
            }
            $d = $rep[$i + 1];
            if ($d >= '0' && $d <= '9') {
                $i++;
                if ($d !== '0' && $hasNamed) {
                    $out .= '\\' . $d;
                    continue;
                }
                $out .= array_key_exists((int)$d, $m) ? ($m[(int)$d][0] ?? '') : '\\' . $d;
                continue;
            }
            if ($d === 'k' && $i + 2 < $n && ($rep[$i + 2] === '<' || $rep[$i + 2] === "'")) {
                $close = $rep[$i + 2] === '<' ? '>' : "'";
                $e = strpos($rep, $close, $i + 3);
                if ($e === false || $e === $i + 3) {
                    $end = $e === false ? $n : $e + 1;
                    $out .= substr($rep, $i, $end - $i);
                    $i = $end - 1;
                    continue;
                }
                $name = substr($rep, $i + 3, $e - $i - 3);
                $key = ctype_digit($name) ? (int)$name : $name;
                if (array_key_exists($key, $m)) {
                    $out .= $m[$key][0] ?? '';
                } else {
                    $out .= substr($rep, $i, $e + 1 - $i);
                }
                $i = $e;
                continue;
            }
            if ($d === 'k') {
                $out .= '\\k';
                $i++;
                continue;
            }
            $out .= '\\';
        }
        return $out;
    }

    public static function replace(string $fn, string $pattern, string|callable $rep, string $string, ?string $options, bool $icase): string|false|null
    {
        [$opt, $syn] = self::opts($options);
        if ($icase) {
            $opt .= 'i';
        }
        if (!self::valid($string)) {
            return null;
        }
        $re = self::compile($fn, $pattern, $opt, $syn);
        if ($re === null) {
            return false;
        }
        $s = self::in($string);
        $hasNamed = (bool)preg_match('/\(\?(<[A-Za-z_]|P<|\')/', $pattern);
        $repU = is_string($rep) ? self::in($rep) : '';
        $out = '';
        $pos = 0;
        $len = strlen($s);
        while (true) {
            $m = self::exec($re, $s, $pos);
            if ($m === null) {
                $out .= substr($s, $pos);
                break;
            }
            $beg = $m[0][1];
            $end = $beg + strlen($m[0][0]);
            $out .= substr($s, $pos, $beg - $pos);
            if (is_string($rep)) {
                $out .= self::substitute($repU, $m, $hasNamed);
            } else {
                $sub = [];
                foreach ($m as $k => $g) {
                    if (is_int($k)) {
                        $sub[$k] = self::out($g[0] ?? '');
                    }
                }
                foreach ($m as $k => $g) {
                    if (is_string($k)) {
                        $sub[$k] = $g[0] === null || $g[0] === '' ? false : self::out($g[0]);
                    }
                }
                $out .= self::in((string)$rep($sub));
            }
            if ($pos < $end) {
                $pos = $end;
            } else {
                if ($pos >= $len) {
                    break;
                }
                $cl = self::charLen($s, $pos);
                $out .= substr($s, $pos, $cl);
                $pos += $cl;
                if ($pos > $len) {
                    break;
                }
            }
        }
        return self::out($out);
    }

    public static function charLen(string $s, int $pos): int
    {
        $b = ord($s[$pos]);
        return $b < 0xC0 ? 1 : ($b < 0xE0 ? 2 : ($b < 0xF0 ? 3 : 4));
    }

    public static function search(string $fn, ?string $pattern, ?string $options, int $mode): array|bool
    {
        [$opt, $syn] = self::opts($options, false);
        self::$searchRegs = null;
        if ($pattern !== null) {
            $re = self::compile($fn, $pattern, $opt, $syn);
            if ($re === null) {
                return false;
            }
            self::$searchRe = [$re, $pattern];
        }
        if (self::$searchRe === null) {
            throw new Error('No pattern was provided');
        }
        if (self::$searchStr === null) {
            throw new Error('No string was provided');
        }
        $str = self::$searchStr;
        $pos = self::$searchPos;
        $u = self::in($str);
        $m = $pos > strlen($str) ? null : self::exec(self::$searchRe[0], $u, self::inPos($str, $pos));
        if ($m === null) {
            self::$searchPos = strlen($str);
            return false;
        }
        $regs = [];
        foreach ($m as $k => $g) {
            $regs[$k] = $g[0] === null ? null : [self::outPos($u, $g[1]), self::out($g[0])];
        }
        self::$searchRegs = $regs;
        $beg = $regs[0][0];
        $end = $beg + strlen($regs[0][1]);
        $r = true;
        if ($mode === 1) {
            $r = [$beg, $end - $beg];
        } elseif ($mode === 2) {
            $r = self::regs();
        }
        self::$searchPos = $pos <= $end ? $end : $pos + 1;
        return $r;
    }

    public static function regs(): array
    {
        $num = [];
        $names = [];
        foreach (self::$searchRegs as $k => $g) {
            if (is_int($k)) {
                $num[$k] = $g === null ? false : $g[1];
            } else {
                $names[$k] = $g === null || $g[1] === '' ? false : $g[1];
            }
        }
        return $num + $names;
    }
}

function mb_regex_encoding(?string $encoding = null): string|bool
{
    if ($encoding === null) {
        return __PhpnMbRe::$enc;
    }
    if (!__PhpnMbRe::setEncoding($encoding)) {
        throw new ValueError('mb_regex_encoding(): Argument #1 ($encoding) must be a valid encoding, "' . $encoding . '" given');
    }
    return true;
}

function mb_regex_set_options(?string $options = null): string
{
    $prev = __PhpnMbRe::optionString(__PhpnMbRe::$opts, __PhpnMbRe::$syntax);
    if ($options !== null) {
        [__PhpnMbRe::$opts, __PhpnMbRe::$syntax] = __PhpnMbRe::parseOptions($options);
    }
    return $prev;
}

function mb_ereg(string $pattern, string $string, &$matches = null): bool
{
    return __phpn_mb_ereg('mb_ereg', $pattern, $string, $matches, false);
}

function mb_eregi(string $pattern, string $string, &$matches = null): bool
{
    return __phpn_mb_ereg('mb_eregi', $pattern, $string, $matches, true);
}

function __phpn_mb_ereg(string $fn, string $pattern, string $string, &$matches, bool $icase): bool
{
    if ($pattern === '') {
        throw new ValueError($fn . '(): Argument #1 ($pattern) must not be empty');
    }
    $matches = [];
    if (!__PhpnMbRe::valid($string)) {
        return false;
    }
    $re = __PhpnMbRe::compile($fn, $pattern, __PhpnMbRe::$opts . ($icase ? 'i' : ''), __PhpnMbRe::$syntax);
    if ($re === null) {
        return false;
    }
    $m = __PhpnMbRe::exec($re, __PhpnMbRe::in($string), 0);
    if ($m === null) {
        return false;
    }
    $matches = __PhpnMbRe::groups($m, true);
    return true;
}

function mb_ereg_replace(string $pattern, string $replacement, string $string, ?string $options = null): string|false|null
{
    return __PhpnMbRe::replace('mb_ereg_replace', $pattern, $replacement, $string, $options, false);
}

function mb_eregi_replace(string $pattern, string $replacement, string $string, ?string $options = null): string|false|null
{
    return __PhpnMbRe::replace('mb_eregi_replace', $pattern, $replacement, $string, $options, true);
}

function mb_ereg_replace_callback(string $pattern, callable $callback, string $string, ?string $options = null): string|false|null
{
    return __PhpnMbRe::replace('mb_ereg_replace_callback', $pattern, $callback, $string, $options, false);
}

function mb_split(string $pattern, string $string, int $limit = -1): array|false
{
    $count = $limit;
    if ($count > 0) {
        $count--;
    }
    if (!__PhpnMbRe::valid($string)) {
        return false;
    }
    $re = __PhpnMbRe::compile('mb_split', $pattern, __PhpnMbRe::$opts, __PhpnMbRe::$syntax);
    if ($re === null) {
        return false;
    }
    $s = __PhpnMbRe::in($string);
    $len = strlen($s);
    $r = [];
    $pos = $chunk = 0;
    while ($count !== 0 && $pos < $len) {
        $m = __PhpnMbRe::exec($re, $s, $pos);
        if ($m === null) {
            break;
        }
        $beg = $m[0][1];
        $end = $beg + strlen($m[0][0]);
        if ($pos < $end) {
            $r[] = __PhpnMbRe::out(substr($s, $chunk, $beg - $chunk));
            $count--;
            $chunk = $pos = $end;
        } else {
            $pos += __PhpnMbRe::charLen($s, $pos);
        }
    }
    $r[] = $len > $chunk ? __PhpnMbRe::out(substr($s, $chunk)) : '';
    return $r;
}

function mb_ereg_match(string $pattern, string $string, ?string $options = null): bool
{
    [$opt, $syn] = __PhpnMbRe::opts($options);
    if (!__PhpnMbRe::valid($string)) {
        return false;
    }
    $re = __PhpnMbRe::compile('mb_ereg_match', $pattern, $opt, $syn);
    if ($re === null) {
        return false;
    }
    return __PhpnMbRe::exec($re, __PhpnMbRe::in($string), 0, true) !== null;
}

function mb_ereg_search_init(string $string, ?string $pattern = null, ?string $options = null): bool
{
    if ($pattern === '') {
        throw new ValueError('mb_ereg_search_init(): Argument #2 ($pattern) must not be empty');
    }
    [$opt, $syn] = __PhpnMbRe::opts($options, false);
    if ($pattern !== null) {
        $re = __PhpnMbRe::compile('mb_ereg_search_init', $pattern, $opt, $syn);
        if ($re === null) {
            return false;
        }
        __PhpnMbRe::$searchRe = [$re, $pattern];
    }
    __PhpnMbRe::$searchStr = $string;
    __PhpnMbRe::$searchRegs = null;
    if (__PhpnMbRe::valid($string)) {
        __PhpnMbRe::$searchPos = 0;
        return true;
    }
    __PhpnMbRe::$searchPos = strlen($string);
    return false;
}

function mb_ereg_search(?string $pattern = null, ?string $options = null): bool
{
    return __PhpnMbRe::search('mb_ereg_search', $pattern, $options, 0);
}

function mb_ereg_search_pos(?string $pattern = null, ?string $options = null): array|false
{
    return __PhpnMbRe::search('mb_ereg_search_pos', $pattern, $options, 1);
}

function mb_ereg_search_regs(?string $pattern = null, ?string $options = null): array|false
{
    return __PhpnMbRe::search('mb_ereg_search_regs', $pattern, $options, 2);
}

function mb_ereg_search_getregs(): array|false
{
    return __PhpnMbRe::$searchRegs !== null && __PhpnMbRe::$searchStr !== null ? __PhpnMbRe::regs() : false;
}

function mb_ereg_search_getpos(): int
{
    return __PhpnMbRe::$searchPos;
}

function mb_ereg_search_setpos(int $offset): bool
{
    if ($offset < 0 && __PhpnMbRe::$searchStr !== null) {
        $offset += strlen(__PhpnMbRe::$searchStr);
    }
    if ($offset < 0 || (__PhpnMbRe::$searchStr !== null && $offset > strlen(__PhpnMbRe::$searchStr))) {
        throw new ValueError('mb_ereg_search_setpos(): Argument #1 ($offset) is out of range');
    }
    __PhpnMbRe::$searchPos = $offset;
    return true;
}

final class __PhpnMb
{
    public static string $language = 'neutral';
    public static string $httpOutput = 'UTF-8';
    private const LANG = [
        'UNI' => 'uni', 'UNIVERSAL' => 'uni', 'NEUTRAL' => 'neutral', 'JA' => 'Japanese', 'JAPANESE' => 'Japanese',
        'EN' => 'English', 'ENGLISH' => 'English', 'KO' => 'Korean', 'KOREAN' => 'Korean', 'ZH-CN' => 'Simplified Chinese',
        'SIMPLIFIED CHINESE' => 'Simplified Chinese', 'ZH-TW' => 'Traditional Chinese', 'TRADITIONAL CHINESE' => 'Traditional Chinese',
        'RU' => 'Russian', 'RUSSIAN' => 'Russian', 'UA' => 'Ukrainian', 'UKRAINIAN' => 'Ukrainian', 'HY' => 'Armenian',
        'ARMENIAN' => 'Armenian', 'TR' => 'Turkish', 'TURKISH' => 'Turkish', 'DE' => 'German', 'GERMAN' => 'German',
    ];

    public static function language(string $l): ?string
    {
        return self::LANG[strtoupper($l)] ?? null;
    }

    /** the MIME charset and transfer encoding for the current language */
    public static function mailEncoding(): array
    {
        return match (self::$language) {
            'Japanese' => ['ISO-2022-JP', 'B', '7bit'],
            'Korean' => ['ISO-2022-KR', 'B', '7bit'],
            'Simplified Chinese' => ['HZ', 'B', '7bit'],
            'Traditional Chinese' => ['BIG-5', 'B', '8bit'],
            'Russian' => ['KOI8-R', 'Q', '8bit'],
            'Ukrainian' => ['KOI8-U', 'Q', '8bit'],
            'Armenian' => ['ArmSCII-8', 'Q', '8bit'],
            'Turkish' => ['ISO-8859-9', 'Q', '8bit'],
            'English' => ['ISO-8859-1', 'Q', '8bit'],
            'German' => ['ISO-8859-15', 'Q', '8bit'],
            default => ['UTF-8', 'B', 'base64'],
        };
    }

    public static function convertVar(mixed &$v, string $to, string $from, array &$seen): bool
    {
        if (is_string($v)) {
            $v = mb_convert_encoding($v, $to, $from);
            return true;
        }
        if (is_array($v)) {
            foreach ($v as $k => &$x) {
                if (is_array($x) && in_array($k, $seen, true)) {
                    return false;
                }
                if (!self::convertVar($x, $to, $from, $seen)) {
                    return false;
                }
            }
            return true;
        }
        if (is_object($v)) {
            $id = spl_object_id($v);
            if (isset($seen['o' . $id])) {
                return false;
            }
            $seen['o' . $id] = true;
            foreach (get_object_vars($v) as $k => $x) {
                if (!self::convertVar($x, $to, $from, $seen)) {
                    return false;
                }
                $v->$k = $x;
            }
            unset($seen['o' . $id]);
        }
        return true;
    }

    public static function collect(mixed $v, string &$buf, array &$seen, int $depth): bool
    {
        if ($depth > 64) {
            return false;
        }
        if (is_string($v)) {
            $buf .= $v;
        } elseif (is_array($v)) {
            foreach ($v as $x) {
                if (!self::collect($x, $buf, $seen, $depth + 1)) {
                    return false;
                }
            }
        } elseif (is_object($v)) {
            $id = spl_object_id($v);
            if (isset($seen[$id])) {
                return false;
            }
            $seen[$id] = true;
            foreach (get_object_vars($v) as $x) {
                if (!self::collect($x, $buf, $seen, $depth + 1)) {
                    return false;
                }
            }
            unset($seen[$id]);
        }
        return true;
    }
}

function mb_convert_variables(string $to_encoding, array|string $from_encoding, mixed &$var, mixed &...$vars): string|false
{
    if (__mb_enc($to_encoding) === false) {
        throw new ValueError('mb_convert_variables(): Argument #1 ($to_encoding) must be a valid encoding, "' . $to_encoding . '" given');
    }
    $list = is_array($from_encoding) ? $from_encoding : explode(',', $from_encoding);
    if (count($list) === 0 || (count($list) === 1 && trim((string)$list[0]) === '')) {
        throw new ValueError('mb_convert_variables(): Argument #2 ($from_encoding) must specify at least one encoding');
    }
    // as PHP: a value of another type is skipped with a warning, an object is deprecated
    $badType = static function ($v, int $depth = 0) use (&$badType): ?string {
        if (is_string($v) || is_object($v) || $depth > 64) {
            return null;
        }
        if (!is_array($v)) {
            return get_debug_type($v);
        }
        foreach ($v as $x) {
            if (($t = $badType($x, $depth + 1)) !== null) {
                return $t;
            }
        }
        return null;
    };
    foreach ([$var, ...$vars] as $i => $v) {
        if (is_object($v)) {
            __deprecated_caller('mb_convert_variables(): Passing an object for argument #' . ($i + 3) . ' $vars to mb_convert_variables() is deprecated, call get_object_vars() first instead');
        } elseif (($t = $badType($v)) !== null) {
            __warn_caller('mb_convert_variables(): Argument #' . ($i + 3) . ' must be of type string|array|object or only contain entries of type string|array|object, ' . $t . ' given');
        }
    }
    $buf = '';
    $seen = [];
    foreach ([$var, ...$vars] as $v) {
        if (!__PhpnMb::collect($v, $buf, $seen, 0)) {
            __warn_caller('mb_convert_variables(): Cannot handle recursive references');
            return false;
        }
    }
    $from = count($list) === 1 ? __mb_enc(trim((string)$list[0])) : __mb_detect($buf, $from_encoding, true);
    if ($from === false && count($list) === 1) {
        throw new ValueError('mb_convert_variables(): Argument #2 ($from_encoding) contains invalid encoding "' . trim((string)$list[0]) . '"');
    }
    if ($from === false) {
        __warn_caller('mb_convert_variables(): Unable to detect encoding');
        return false;
    }
    $seen = [];
    __PhpnMb::convertVar($var, $to_encoding, $from, $seen);
    foreach ($vars as $i => $_) {
        __PhpnMb::convertVar($vars[$i], $to_encoding, $from, $seen);
    }
    return $from;
}

function mb_language(?string $language = null): string|bool
{
    if ($language === null) {
        return __PhpnMb::$language;
    }
    $l = __PhpnMb::language($language);
    if ($l === null) {
        throw new ValueError('mb_language(): Argument #1 ($language) must be a valid language, "' . $language . '" given');
    }
    __PhpnMb::$language = $l;
    return true;
}

function mb_http_input(?string $type = null): array|string|false
{
    if ($type !== null && !in_array(strtoupper($type), ['G', 'P', 'C', 'S', 'I', 'L'], true)) {
        throw new ValueError('mb_http_input(): Argument #1 ($type) must be one of "G", "P", "C", "S", "I", or "L"');
    }
    if ($type !== null && strtoupper($type) === 'I') {
        return [];
    }
    if ($type !== null && strtoupper($type) === 'L') {
        return '';
    }
    return false;
}

function mb_http_output(?string $encoding = null): string|bool
{
    if ($encoding === null) {
        return __PhpnMb::$httpOutput;
    }
    $e = __mb_enc($encoding);
    if ($e === false) {
        throw new ValueError('mb_http_output(): Argument #1 ($encoding) must be a valid encoding, "' . $encoding . '" given');
    }
    __PhpnMb::$httpOutput = $e;
    return true;
}

function mb_parse_str(string $string, &$result): bool
{
    parse_str($string, $result);
    return true;
}

function mb_output_handler(string $string, int $status): string
{
    return $string;
}

function mb_get_info(string $type = 'all'): array|string|int|false|null
{
    $info = [
        'internal_encoding' => mb_internal_encoding(),
        'http_output' => __PhpnMb::$httpOutput,
        'http_output_conv_mimetypes' => '^(text/|application/xhtml\+xml)',
        'mail_charset' => __PhpnMb::mailEncoding()[0],
        'mail_header_encoding' => __PhpnMb::mailEncoding()[1] === 'B' ? 'BASE64' : 'Quoted-Printable',
        'mail_body_encoding' => __PhpnMb::mailEncoding()[2] === 'base64' ? 'BASE64' : __PhpnMb::mailEncoding()[2],
        'illegal_chars' => __mb_illegal(),
        'encoding_translation' => 'Off',
        'language' => __PhpnMb::$language,
        'detect_order' => mb_detect_order(),
        'substitute_character' => mb_substitute_character(),
        'strict_detection' => 'Off',
    ];
    $t = strtolower($type);
    if ($t === 'all') {
        return $info;
    }
    if ($t === 'http_input') {
        return null;
    }
    if (!array_key_exists($t, $info)) {
        __warn_caller('mb_get_info(): argument #1 ($type) must be a valid type');
        return false;
    }
    return $info[$t];
}

function mb_encode_mimeheader(string $string, ?string $charset = null, ?string $transfer_encoding = null, string $newline = "\r\n", int $indent = 0): string
{
    if ($charset === null) {
        $charset = __PhpnMb::mailEncoding()[0];
        if ($charset === 'UTF-8' && __PhpnMb::$language === 'neutral') {
            $charset = 'UTF-8';
        }
    }
    $cs = __mb_enc($charset);
    if ($cs === false) {
        throw new ValueError('mb_encode_mimeheader(): Argument #2 ($charset) must be a valid encoding, "' . $charset . '" given');
    }
    $mode = 'B';
    if ($transfer_encoding !== null && $transfer_encoding !== '' && strtoupper($transfer_encoding[0]) === 'Q') {
        $mode = 'Q';
    }
    $dep = [
        'Quoted-Printable' => 'Handling QPrint via mbstring is deprecated; use quoted_printable_encode/quoted_printable_decode instead',
        'BASE64' => 'Handling Base64 via mbstring is deprecated; use base64_encode/base64_decode instead',
        'UUENCODE' => 'Handling Uuencode via mbstring is deprecated; use convert_uuencode/convert_uudecode instead',
        'HTML-ENTITIES' => 'Handling HTML entities via mbstring is deprecated; use htmlspecialchars, htmlentities, or mb_encode_numericentity/mb_decode_numericentity instead',
    ][$cs] ?? null;
    if ($dep !== null) {
        __deprecated_caller('mb_encode_mimeheader(): ' . $dep);
    }
    $mime = $cs === 'Quoted-Printable' ? false : @mb_preferred_mime_name($cs);
    if ($mime === false || $mime === '') {
        throw new ValueError('mb_encode_mimeheader(): Argument #2 ($charset) "' . $cs . '" cannot be used for MIME header encoding');
    }
    if (($z = strpos($newline, "\0")) !== false) {
        $newline = substr($newline, 0, $z);
    }
    $newline = substr($newline, 0, 8);
    if ($indent < 0 || $indent >= 74) {
        $indent = 0;
    }
    $u = @mb_convert_encoding($string, 'UTF-8', mb_internal_encoding());
    if ($u === '') {
        return '';
    }
    // as PHP: words of printable ASCII (but '=', '?' and '_') separated by spaces stay as they are, folded at a
    // space before the word that takes a line past 74 columns; from the first word that needs it (or where
    // folding fails), the rest is transfer-encoded in words of at most 75 columns
    preg_match_all('/( *)([^ ]*)/', $u, $m, PREG_SET_ORDER);
    $toks = [];
    foreach ($m as [$_, $sp, $w]) {
        if ($sp === '' && $w === '') {
            continue;
        }
        $toks[] = [$sp, $w];
    }
    $special = static fn(string $w): bool => (bool)preg_match('/[^\x21-\x3C\x3E\x40-\x5E\x60-\x7E]/', $w);
    $out = '';
    $line = $indent;
    $n = count($toks);
    $rest = static function (int $k, bool $skipSpace) use ($toks, $n): string {
        $r = '';
        for ($j = $k; $j < $n; $j++) {
            $r .= ($j === $k && $skipSpace ? substr($toks[$j][0], 1) : $toks[$j][0]) . $toks[$j][1];
        }
        return $r;
    };
    $encodeFrom = null; // [plain output, line length, text to encode, has separator]
    $foldable = false;  // a single space between the current word and the previous one on this line
    $lastSep = -1;      // offset in $out of that space
    $lineAtSep = 0;
    for ($k = 0; $k < $n && $encodeFrom === null; $k++) {
        [$sp, $w] = $toks[$k];
        if ($w === '') { // trailing spaces: a single one is dropped, unless the word before it is too long for a line
            if ($k > 0 && strlen($sp) === 1) {
                $pw = $toks[$k - 1];
                if (($k === 1 ? strlen($pw[0]) + 1 : 0) + strlen($pw[1]) > 74) {
                    $encodeFrom = $k === 1 ? ['', $indent, $rest(0, false), false] : [substr($out, 0, $lastSep) . ' ', $lineAtSep + 1, $pw[1] . $rest($k, false), true];
                    break;
                }
                return $out;
            }
            return $out . $sp;
        }
        if ($k === 0) {
            if ($special($w)) {
                $encodeFrom = ['', $line, $rest(0, false), false];
                break;
            }
            $out .= $sp;
            $line += strlen($sp);
        } else {
            if ($special($w)) {
                $encodeFrom = [$out . ' ', $line + 1, $rest($k, true), true];
                break;
            }
            if (strlen($sp) >= 2 && $line + strlen($sp) > 75) {
                $encodeFrom = [$out . ' ', $line + 1, $rest($k, true), true];
                break;
            }
            $foldable = strlen($sp) === 1;
            $lastSep = strlen($out);
            $lineAtSep = $line;
            $out .= $sp;
            $line += strlen($sp);
        }
        $out .= $w;
        $line += strlen($w);
        $last = $k === $n - 1 || ($k === $n - 2 && $toks[$n - 1][1] === '');
        if ($line > 75 && !($last && $k < $n - 1)) {
            $more = !$last; // another word follows
            if ($foldable && $k > 0 && (!$more || 1 + strlen($w) <= 74)) {
                $out = substr($out, 0, $lastSep) . $newline . ' ' . $w;
                $line = strlen($w);
                $foldable = false;
            } elseif ($more) {
                // the word cannot be folded: it is encoded, with what follows
                if ($k === 0) {
                    $encodeFrom = ['', $indent, $rest(0, false), false];
                } else {
                    $encodeFrom = [substr($out, 0, $lastSep) . ' ', $lineAtSep + 1, $toks[$k][1] . $rest($k + 1, false), true];
                }
            }
        }
    }
    if ($encodeFrom === null) {
        return $out;
    }
    [$out, $line, $text, $sep] = $encodeFrom;
    $prefix = '=?' . $mime . '?' . $mode . '?';
    $tenc = static fn(string $b): string => $mode === 'B' ? base64_encode($b) : __phpn_mime_q($b);
    // a word that would start too far right goes to the next line
    if (($sep ? $line - 1 : $line) + strlen($prefix) >= 61) {
        $out = ($sep ? substr($out, 0, -1) : $out) . $newline . ' ';
        $line = 0;
    }
    $chunk = '';
    $subst = mb_substitute_character();
    mb_substitute_character(0x3F); // characters the charset lacks become '?'
    foreach (mb_str_split($text, 1, 'UTF-8') as $c) {
        $try = $chunk . $c;
        $len = strlen($prefix) + strlen($tenc(@mb_convert_encoding($try, $cs, 'UTF-8'))) + 2;
        if ($chunk !== '' && $line + $len > 75) {
            $out .= $prefix . $tenc(@mb_convert_encoding($chunk, $cs, 'UTF-8')) . '?=' . $newline . ' ';
            $line = 0;
            $chunk = $c;
            continue;
        }
        $chunk = $try;
    }
    $out .= $prefix . $tenc(@mb_convert_encoding($chunk, $cs, 'UTF-8')) . '?=';
    mb_substitute_character($subst);
    return $out;
}

function __phpn_mime_q(string $s): string
{
    $r = '';
    $n = strlen($s);
    for ($i = 0; $i < $n; $i++) {
        $o = ord($s[$i]);
        $r .= (ctype_alpha($s[$i]) || strpos('!*+-/', $s[$i]) !== false) ? $s[$i] : sprintf('=%02X', $o);
    }
    return $r;
}

function mb_decode_mimeheader(string $string): string
{
    $internal = mb_internal_encoding();
    $s = preg_replace('/\r?\n[ \t]+/', ' ', $string);
    $out = '';
    $pos = 0;
    $lastEncoded = false;
    while (preg_match('/=\?([^?\s]+)\?([BbQq])\?([^?\s]*)\?=/', $s, $m, PREG_OFFSET_CAPTURE, $pos)) {
        $between = substr($s, $pos, $m[0][1] - $pos);
        if (!($lastEncoded && trim($between, " \t") === '')) {
            $out .= mb_convert_encoding($between, $internal, 'ASCII');
        }
        $cs = $m[1][0];
        if (($p = strpos($cs, '*')) !== false) {
            $cs = substr($cs, 0, $p);
        }
        $data = $m[3][0];
        if (strtoupper($m[2][0]) === 'B') {
            $raw = base64_decode($data);
        } else {
            $raw = preg_replace_callback('/=([0-9A-Fa-f]{2})/', fn($x) => chr(hexdec($x[1])), str_replace('_', ' ', $data));
        }
        if (__mb_enc($cs) !== false) {
            $out .= mb_convert_encoding((string)$raw, $internal, $cs);
        } else {
            $out .= $m[0][0];
        }
        $pos = $m[0][1] + strlen($m[0][0]);
        $lastEncoded = true;
    }
    return $out . substr($s, $pos);
}

function mb_convert_kana(string $string, string $mode = 'KV', ?string $encoding = null): string
{
    $enc = $encoding ?? mb_internal_encoding();
    if (__mb_enc($enc) === false) {
        throw new ValueError('mb_convert_kana(): Argument #3 ($encoding) must be a valid encoding, "' . $enc . '" given');
    }
    $flags = [];
    foreach (str_split($mode) as $c) {
        if (!str_contains('rRnNaAsSkKhHcCvVM', $c)) {
            throw new ValueError('mb_convert_kana(): Argument #2 ($mode) contains invalid flag: \'' . $c . '\'');
        }
        $flags[$c] = true;
    }
    $pairs = [['r', 'R'], ['n', 'N'], ['a', 'A'], ['s', 'S'], ['k', 'K'], ['h', 'H'], ['c', 'C'], ['k', 'h'], ['K', 'H']];
    foreach ($pairs as [$a, $b]) {
        if (isset($flags[$a], $flags[$b]) && !($a === 'k' && $b === 'h') && !($a === 'K' && $b === 'H')) {
            throw new ValueError('mb_convert_kana(): Argument #2 ($mode) must not combine \'' . $a . '\' and \'' . $b . '\' flags');
        }
    }
    $cps = __mb_cps(mb_convert_encoding($string, 'UTF-8', $enc), 'UTF-8');
    $out = [];
    $n = count($cps);
    for ($i = 0; $i < $n; $i++) {
        $c = $cps[$i];
        if ($c < 0) {
            $out[] = $c;
            continue;
        }
        $a = isset($flags['a']) || isset($flags['A']);
        if ((isset($flags['A']) && $c >= 0x21 && $c <= 0x7E && $c !== 0x22 && $c !== 0x27 && $c !== 0x5C && $c !== 0x7E)
            || (!$a && isset($flags['R']) && (($c >= 0x41 && $c <= 0x5A) || ($c >= 0x61 && $c <= 0x7A)))
            || (!$a && isset($flags['N']) && $c >= 0x30 && $c <= 0x39)) {
            $out[] = $c + 0xFEE0;
            continue;
        }
        if ((isset($flags['a']) && $c >= 0xFF01 && $c <= 0xFF5E && !in_array($c, [0xFF02, 0xFF07, 0xFF3C, 0xFF5E], true))
            || (!isset($flags['a']) && isset($flags['r']) && (($c >= 0xFF21 && $c <= 0xFF3A) || ($c >= 0xFF41 && $c <= 0xFF5A)))
            || (!isset($flags['a']) && isset($flags['n']) && $c >= 0xFF10 && $c <= 0xFF19)) {
            $out[] = $c - 0xFEE0;
            continue;
        }
        if (isset($flags['S']) && $c === 0x20) {
            $out[] = 0x3000;
            continue;
        }
        if (isset($flags['s']) && $c === 0x3000) {
            $out[] = 0x20;
            continue;
        }
        if (isset($flags['c']) && $c >= 0x30A1 && $c <= 0x30F3) {
            $out[] = $c - 0x60;
            continue;
        }
        if (isset($flags['C']) && $c >= 0x3041 && $c <= 0x3093) {
            $out[] = $c + 0x60;
            continue;
        }
        if ((isset($flags['K']) || isset($flags['H'])) && $c >= 0xFF61 && $c <= 0xFF9F) {
            $next = $cps[$i + 1] ?? 0;
            $w = __PhpnKana::toWide($c, isset($flags['V']) ? $next : 0, isset($flags['H']) && !isset($flags['K']));
            if ($w !== null) {
                $out[] = $w[0];
                $i += $w[1];
                continue;
            }
        }
        if ((isset($flags['k']) && $c >= 0x30A1 && $c <= 0x30FC) || (isset($flags['h']) && $c >= 0x3041 && $c <= 0x309C)
            || ((isset($flags['k']) || isset($flags['h'])) && in_array($c, [0x3001, 0x3002, 0x300C, 0x300D, 0x30FB, 0x309B, 0x309C, 0x30FC], true))) {
            $h = __PhpnKana::toHalf($c);
            if ($h !== null) {
                array_push($out, ...$h);
                continue;
            }
        }
        $out[] = $c;
    }
    return mb_convert_encoding(__mb_from_cps($out, 'UTF-8'), $enc, 'UTF-8');
}

final class __PhpnKana
{
    /** half-width katakana U+FF61..U+FF9F as full-width katakana */
    private const WIDE = [0x3002, 0x300C, 0x300D, 0x3001, 0x30FB, 0x30F2, 0x30A1, 0x30A3, 0x30A5, 0x30A7, 0x30A9, 0x30E3,
        0x30E5, 0x30E7, 0x30C3, 0x30FC, 0x30A2, 0x30A4, 0x30A6, 0x30A8, 0x30AA, 0x30AB, 0x30AD, 0x30AF, 0x30B1, 0x30B3,
        0x30B5, 0x30B7, 0x30B9, 0x30BB, 0x30BD, 0x30BF, 0x30C1, 0x30C4, 0x30C6, 0x30C8, 0x30CA, 0x30CB, 0x30CC, 0x30CD,
        0x30CE, 0x30CF, 0x30D2, 0x30D5, 0x30D8, 0x30DB, 0x30DE, 0x30DF, 0x30E0, 0x30E1, 0x30E2, 0x30E4, 0x30E6, 0x30E8,
        0x30E9, 0x30EA, 0x30EB, 0x30EC, 0x30ED, 0x30EF, 0x30F3, 0x309B, 0x309C];

    /** @return array{0: int, 1: int}|null [full-width code point, extra code points consumed] */
    public static function toWide(int $c, int $next, bool $hira): ?array
    {
        $w = self::WIDE[$c - 0xFF61];
        $used = 0;
        if ($next === 0xFF9E && (($w >= 0x30AB && $w <= 0x30C8 && ($w % 2 === 1 || $w >= 0x30C4) ) || ($w >= 0x30CF && $w <= 0x30DB) || $w === 0x30A6)) {
            if ($w === 0x30A6) {
                $w = 0x30F4;
            } elseif ($w >= 0x30CF && $w <= 0x30DB) {
                $w += 1;
            } else {
                $w += 1;
            }
            $used = 1;
        } elseif ($next === 0xFF9F && $w >= 0x30CF && $w <= 0x30DB) {
            $w += 2;
            $used = 1;
        }
        if ($hira && $w >= 0x30A1 && $w <= 0x30F3) {
            $w -= 0x60;
        }
        return [$w, $used];
    }

    /** @return list<int>|null */
    public static function toHalf(int $c): ?array
    {
        if ($c >= 0x3041 && $c <= 0x3093) {
            $c += 0x60;
        }
        $i = array_search($c, self::WIDE, true);
        if ($i !== false) {
            return [0xFF61 + $i];
        }
        foreach (self::WIDE as $k => $w) {
            if ($w + 1 === $c && $w >= 0x30AB && $w <= 0x30DB) {
                return [0xFF61 + $k, 0xFF9E];
            }
            if ($w + 2 === $c && $w >= 0x30CF && $w <= 0x30DB) {
                return [0xFF61 + $k, 0xFF9F];
            }
        }
        if ($c === 0x30F4) {
            return [0xFF73, 0xFF9E];
        }
        return null;
    }
}

function mb_send_mail(string $to, string $subject, string $message, array|string $additional_headers = [], ?string $additional_params = null): bool
{
    $args = [1 => ['to', $to], 2 => ['subject', $subject], 3 => ['message', $message]];
    if (is_string($additional_headers)) {
        $args[4] = ['additional_headers', $additional_headers];
    }
    if ($additional_params !== null) {
        $args[5] = ['additional_params', $additional_params];
    }
    foreach ($args as $i => [$name, $v]) {
        if (str_contains($v, "\0")) {
            throw new ValueError('mb_send_mail(): Argument #' . $i . ' ($' . $name . ') must not contain any null bytes');
        }
    }
    // phpn has no mail transport (PHP's mail() hands the message to sendmail): the send fails
    return false;
}
