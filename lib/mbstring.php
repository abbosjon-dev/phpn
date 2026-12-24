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
    /** the regex encoding; '' until first needed: then that of the ini settings (internal_encoding), as at startup */
    public static string $enc = '';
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

    public static function enc(): string
    {
        if (self::$enc === '') {
            $e = ini_get('mbstring.internal_encoding') ?: (ini_get('internal_encoding') ?: (ini_get('default_charset') ?: 'UTF-8'));
            if (!self::setEncoding($e)) {
                self::$enc = 'UTF-8';
            }
        }
        return self::$enc;
    }

    private static function pcreEnc(): string
    {
        return self::enc() === 'UCS-4' ? 'UTF-32BE' : (self::enc() === 'UCS-4LE' ? 'UTF-32LE' : (self::enc() === 'UTF-16' ? 'UTF-16BE' : (self::enc() === 'KOI8R' ? 'KOI8-R' : self::enc())));
    }

    public static function utf8(): bool
    {
        return self::enc() === 'UTF-8' || self::enc() === 'ASCII';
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
    /** @var array<string, string> the options each pattern was last compiled with */
    private static array $cacheKeys = [];

    public static function compile(string $fn, string $pattern, string $opt, string $syn): ?string
    {
        if (!self::valid($pattern)) {
            __warn_caller($fn . '(): Pattern is not valid under ' . self::enc() . ' encoding');
            return null;
        }
        // PHP caches one compiled regex per pattern string: compiling it again with other options replaces it,
        // and if it was the mb_ereg_search_*() regex, that one is gone (bug #72399)
        $key = $opt . '/' . $syn . '/' . self::enc();
        $old = self::$cacheKeys[$pattern] ?? null;
        if ($old !== $key) {
            if ($old !== null && self::$searchRe !== null && self::$searchRe[1] === $pattern) {
                self::$searchRe = null;
                self::$searchRegs = null;
            }
            self::$cacheKeys[$pattern] = $key;
        }
        $p = self::in($pattern);
        if ($syn === 'b') {
            $p = self::fromBasic($p);
        }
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
        // Oniguruma allows a group name more than once
        $f = $named ? 'uJ' : 'u';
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

    /** POSIX basic syntax ('b'): \\( \\) \\{ \\} are the operators, ( ) { } + ? | are plain characters */
    private static function fromBasic(string $p): string
    {
        $out = '';
        $n = strlen($p);
        $class = false;
        for ($i = 0; $i < $n; $i++) {
            $c = $p[$i];
            if ($class) {
                $out .= $c;
                if ($c === ']') {
                    $class = false;
                }
            } elseif ($c === '\\' && $i + 1 < $n) {
                $d = $p[++$i];
                $out .= strpbrk($d, '(){}') !== false ? $d : '\\' . $d;
            } elseif (strpbrk($c, '(){}+?|') !== false) {
                $out .= '\\' . $c;
            } else {
                if ($c === '[') {
                    $class = true;
                    if (($p[$i + 1] ?? '') === '^') {
                        $out .= '[^';
                        $i++;
                        $c = '';
                    }
                    if (($p[$i + 1] ?? '') === ']') {
                        $out .= ($c === '' ? '' : '[') . ']';
                        $i++;
                        continue;
                    }
                }
                $out .= $c;
            }
        }
        return $out;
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

    /**
     * every match from the start, in one preg_match_all() (the subject's UTF-8 is checked once, not per match), or
     * null when one of them is empty: after an empty match Oniguruma moves on by a character where PCRE first looks
     * for a non-empty match at the same place, so such subjects take the match-by-match loop
     */
    public static function execAll(string $re, string $s): ?array
    {
        if (!@preg_match_all($re, $s, $all, PREG_SET_ORDER | PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL)) {
            return @preg_last_error() === PREG_NO_ERROR ? [] : null;
        }
        foreach ($all as $m) {
            if ($m[0][0] === '') {
                return null;
            }
        }
        return $all;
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
        $all = self::execAll($re, $s);
        $ai = 0;
        while (true) {
            $m = $all === null ? self::exec($re, $s, $pos) : ($all[$ai++] ?? null);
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
        return __PhpnMbRe::enc();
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
    $all = __PhpnMbRe::execAll($re, $s);
    $ai = 0;
    while ($count !== 0 && $pos < $len) {
        $m = $all === null ? __PhpnMbRe::exec($re, $s, $pos) : ($all[$ai++] ?? null);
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
    public static string $httpOutput = 'UTF-8';
    /** the MIME charset and transfer encoding for the current language */
    public static function mailEncoding(): array
    {
        return match (__mb_lang()) {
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

    public static function convertVar(mixed &$v, string $to, string $from, array &$seen, int $arg): bool
    {
        if (is_object($v)) { // as PHP: for every object met, at any depth
            __deprecated_caller('mb_convert_variables(): Passing an object for argument #' . $arg . ' $vars to mb_convert_variables() is deprecated, call get_object_vars() first instead');
        }
        if (is_string($v)) {
            $v = mb_convert_encoding($v, $to, $from);
            return true;
        }
        if (is_array($v)) {
            foreach ($v as $k => &$x) {
                if (is_array($x) && in_array($k, $seen, true)) {
                    return false;
                }
                if (!self::convertVar($x, $to, $from, $seen, $arg)) {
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
                if (!self::convertVar($x, $to, $from, $seen, $arg)) {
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
    if (__mb_enc(explode("\0", $to_encoding, 2)[0]) === false) { // as PHP: the name ends at a NUL byte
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
        if (!is_object($v) && ($t = $badType($v)) !== null) {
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
    $one = count($list) === 1 && strcasecmp(trim((string)$list[0]), 'auto') !== 0;
    $from = $one ? __mb_enc(trim((string)$list[0])) : __mb_detect($buf, $from_encoding, true);
    if ($from === false && $one) {
        throw new ValueError('mb_convert_variables(): Argument #2 ($from_encoding) contains invalid encoding "' . explode("\0", trim((string)$list[0]), 2)[0] . '"');
    }
    if ($from === false) {
        __warn_caller('mb_convert_variables(): Unable to detect encoding');
        return false;
    }
    $seen = [];
    __PhpnMb::convertVar($var, $to_encoding, $from, $seen, 3);
    foreach ($vars as $i => $_) {
        __PhpnMb::convertVar($vars[$i], $to_encoding, $from, $seen, $i + 4);
    }
    return $from;
}

function mb_language(?string $language = null): string|bool
{
    if ($language === null) {
        return __mb_lang();
    }
    // as PHP: through the ini setting (the runtime checks the name)
    if (@ini_set('mbstring.language', $language) === false) {
        throw new ValueError('mb_language(): Argument #1 ($language) must be a valid language, "' . $language . '" given');
    }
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
    // the names and values are converted to the internal encoding: what is invalid in it becomes the substitute
    $scrub = static function (array $a) use (&$scrub): array {
        $out = [];
        foreach ($a as $k => $v) {
            $out[is_string($k) ? mb_scrub($k) : $k] = is_array($v) ? $scrub($v) : mb_scrub($v);
        }
        return $out;
    };
    $result = $scrub($result);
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
        'language' => __mb_lang(),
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
        if ($charset === 'UTF-8' && __mb_lang() === 'neutral') {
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
        // ASCII letters only, whatever the locale (as PHP's mime header encoder)
        $r .= (($o | 0x20) >= 0x61 && ($o | 0x20) <= 0x7A) || strpos('!*+-/', $s[$i]) !== false ? $s[$i] : sprintf('=%02X', $o);
    }
    return $r;
}

function mb_decode_mimeheader(string $string): string
{
    // ported from PHP's mb_mime_header_decode: the code points are collected, then encoded once in the
    // internal encoding with '?' for what it cannot hold
    $p = 0;
    $e = strlen($string);
    $space = false;
    $cps = [];
    while ($p < $e) {
        $c = $string[$p];
        if ($c === '=' && ($string[$p + 1] ?? '') === '?' && $e - $p >= 6) {
            $q = strpos($string, '?', $p + 2);
            if ($q !== false && $e - $q >= 3) {
                $t = __mb_mime_word($string, $p, $e, $cps);
                if ($t !== null) {
                    $p = $t;
                    $space = false;
                    while ($p < $e && strpbrk($string[$p], "\n\r\t ") !== false) {
                        $p++;
                        $space = true;
                    }
                    continue;
                }
            }
        }
        if ($space) {
            $cps[] = 0x20;
            $space = false;
        }
        if ($c !== "\n" && $c !== "\r") {
            $end = $p + 1;
            while ($end < $e && strpbrk($string[$end], "=\n\r") === false) {
                $end++;
            }
            array_push($cps, ...__mb_cps(substr($string, $p, $end - $p), 'ASCII'));
            $p = $end;
        }
        if ($p < $e && ($string[$p] === "\n" || $string[$p] === "\r")) {
            do {
                $p++;
            } while ($p < $e && strpbrk($string[$p], "\n\r\t ") !== false);
            if ($p < $e) {
                $cps[] = 0x20;
            }
        }
    }
    if ($cps === [] && mb_internal_encoding() === 'UUENCODE') {
        // PHP flushes its UUENCODE writer even for no input: the header and an empty line's length byte
        return "begin 0644 filename\n ";
    }
    $sub = mb_substitute_character();
    mb_substitute_character(0x3F);
    try {
        return __mb_from_cps($cps, mb_internal_encoding());
    } finally {
        mb_substitute_character($sub);
    }
}

/** one RFC 2047 encoded word at $p: its code points are appended, the offset after it is returned */
function __mb_mime_word(string $s, int $p, int $e, array &$cps): ?int
{
    $st = $p + 2;
    $ce = strpos($s, '?', $st);
    if ($ce === false || $ce >= $e) {
        return null;
    }
    $enc = $s[$ce + 1] ?? '';
    $p = $ce + 2;
    if ($p >= $e || $s[$p++] !== '?') {
        return null;
    }
    $cs = substr($s, $st, $ce - $st);
    if (str_contains($cs, "\0") || __mb_enc($cs) === false) {
        return null;
    }
    $em = strpos($s, '?=', $p);
    if ($em !== false && $em < $e) {
        $e = $em;
    } elseif ($p < $e && $s[$e - 1] === '?') {
        $e--;
    }
    $buf = '';
    if ($enc === 'Q' || $enc === 'q') {
        while ($p < $e) {
            $c = $s[$p++];
            if ($c === '_') {
                $buf .= ' ';
                continue;
            }
            if ($c === '=' && $e - $p >= 2) {
                $c2 = $s[$p++];
                $c3 = $s[$p++];
                if (ctype_xdigit($c2) && ctype_xdigit($c3)) {
                    $buf .= chr(hexdec($c2 . $c3));
                    continue;
                }
                if ($c2 === "\r") {
                    if ($c3 !== "\n") {
                        $p--;
                    }
                    continue;
                }
                if ($c2 === "\n") {
                    $p--;
                    continue;
                }
            }
            $buf .= $c;
        }
    } elseif ($enc === 'B' || $enc === 'b') {
        $bits = 0;
        $cache = 0;
        while ($p < $e) {
            $c = $s[$p++];
            if (strpbrk($c, "\r\n \t=") !== false) {
                continue;
            }
            $d = strpos('ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789+/', $c);
            if ($d === false) {
                $buf .= '?';
                continue;
            }
            $bits += 6;
            $cache = ($cache << 6) | $d;
            if ($bits === 24) {
                $buf .= chr($cache >> 16) . chr(($cache >> 8) & 0xFF) . chr($cache & 0xFF);
                $bits = $cache = 0;
            }
        }
        if ($bits === 18) {
            $buf .= chr(($cache >> 10) & 0xFF) . chr(($cache >> 2) & 0xFF);
        } elseif ($bits === 12) {
            $buf .= chr(($cache >> 4) & 0xFF);
        }
    } else {
        return null;
    }
    array_push($cps, ...__mb_cps($buf, $cs));
    return $e + 2;
}

function mb_convert_kana(string $string, string $mode = 'KV', ?string $encoding = null): string
{
    // ported from PHP's mb_convert_kana and libmbfl's mb_convert_kana_codepoint; the flag bits follow
    // translit_kana_jisx0201_jisx0208.h (bit i is the i-th letter of FLAGS, 'V' is the glue bit)
    $opt = 0;
    for ($i = 0, $n = strlen($mode); $i < $n; $i++) {
        $c = $mode[$i];
        if ($c === 'A') {
            $opt |= 0x7;
        } elseif ($c === 'a') {
            $opt |= 0x700;
        } else {
            $k = strpos(__PhpnKana::FLAGS, $c);
            if ($k === false) {
                throw new ValueError('mb_convert_kana(): Argument #2 ($mode) contains invalid flag: \'' . $c . '\'');
            }
            $opt |= 1 << $k;
        }
    }
    $bad = (($opt & 0xFF00) >> 8) & $opt;
    if ($bad) {
        for ($i = 0; ($bad & 1) === 0; $bad >>= 1, $i++);
        $f1 = __PhpnKana::FLAGS[$i];
        $f2 = __PhpnKana::FLAGS[$i + 8];
        if (($f1 === 'R' || $f1 === 'N') && ($opt & 0x1)) {
            $f1 = 'A';
        }
        if (($f2 === 'r' || $f2 === 'n') && ($opt & 0x100)) {
            $f2 = 'a';
        }
        throw new ValueError("mb_convert_kana(): Argument #2 (\$mode) must not combine '$f1' and '$f2' flags");
    }
    if (($opt & 0x20) && ($opt & 0x10)) {
        throw new ValueError("mb_convert_kana(): Argument #2 (\$mode) must not combine 'H' and 'K' flags");
    }
    foreach ([[0x2000, 'h'], [0x1000, 'k']] as [$bit, $f]) {
        if ($opt & $bit) {
            if ($opt & 0x80) {
                throw new ValueError("mb_convert_kana(): Argument #2 (\$mode) must not combine '$f' and 'C' flags");
            }
            if ($opt & 0x8000) {
                throw new ValueError("mb_convert_kana(): Argument #2 (\$mode) must not combine '$f' and 'c' flags");
            }
            break;
        }
    }
    $enc = $encoding ?? mb_internal_encoding();
    if (__mb_enc($enc) === false) {
        throw new ValueError('mb_convert_kana(): Argument #3 ($encoding) must be a valid encoding, "' . $enc . '" given');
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
        $consumed = false;
        $second = 0;
        $out[] = __PhpnKana::convert($c, $cps[$i + 1] ?? 0, $consumed, $second, $opt);
        if ($second) {
            $out[] = $second;
        }
        if ($consumed) {
            $i++;
        }
    }
    return mb_convert_encoding(__mb_from_cps($out, 'UTF-8'), $enc, 'UTF-8');
}

final class __PhpnKana
{
    public const FLAGS = 'ARNSKHMCarnskhmcV';

    /** low bytes of the full-width katakana / hiragana for U+FF60..U+FF9F (libmbfl's tables) */
    private const H2KATA = [0x00, 0x02, 0x0C, 0x0D, 0x01, 0xFB, 0xF2, 0xA1, 0xA3, 0xA5, 0xA7, 0xA9, 0xE3, 0xE5, 0xE7, 0xC3,
        0xFC, 0xA2, 0xA4, 0xA6, 0xA8, 0xAA, 0xAB, 0xAD, 0xAF, 0xB1, 0xB3, 0xB5, 0xB7, 0xB9, 0xBB, 0xBD, 0xBF, 0xC1, 0xC4,
        0xC6, 0xC8, 0xCA, 0xCB, 0xCC, 0xCD, 0xCE, 0xCF, 0xD2, 0xD5, 0xD8, 0xDB, 0xDE, 0xDF, 0xE0, 0xE1, 0xE2, 0xE4, 0xE6,
        0xE8, 0xE9, 0xEA, 0xEB, 0xEC, 0xED, 0xEF, 0xF3, 0x9B, 0x9C];
    private const H2HIRA = [0x00, 0x02, 0x0C, 0x0D, 0x01, 0xFB, 0x92, 0x41, 0x43, 0x45, 0x47, 0x49, 0x83, 0x85, 0x87, 0x63,
        0xFC, 0x42, 0x44, 0x46, 0x48, 0x4A, 0x4B, 0x4D, 0x4F, 0x51, 0x53, 0x55, 0x57, 0x59, 0x5B, 0x5D, 0x5F, 0x61, 0x64,
        0x66, 0x68, 0x6A, 0x6B, 0x6C, 0x6D, 0x6E, 0x6F, 0x72, 0x75, 0x78, 0x7B, 0x7E, 0x7F, 0x80, 0x81, 0x82, 0x84, 0x86,
        0x88, 0x89, 0x8A, 0x8B, 0x8C, 0x8D, 0x8F, 0x93, 0x9B, 0x9C];
    /** half-width forms of U+30A1..U+30F4: low byte of the kana, low byte of the sound mark or 0 */
    private const Z2HAN = [0x67, 0, 0x71, 0, 0x68, 0, 0x72, 0, 0x69, 0, 0x73, 0, 0x6A, 0, 0x74, 0, 0x6B, 0, 0x75, 0,
        0x76, 0, 0x76, 0x9E, 0x77, 0, 0x77, 0x9E, 0x78, 0, 0x78, 0x9E, 0x79, 0, 0x79, 0x9E, 0x7A, 0, 0x7A, 0x9E,
        0x7B, 0, 0x7B, 0x9E, 0x7C, 0, 0x7C, 0x9E, 0x7D, 0, 0x7D, 0x9E, 0x7E, 0, 0x7E, 0x9E, 0x7F, 0, 0x7F, 0x9E,
        0x80, 0, 0x80, 0x9E, 0x81, 0, 0x81, 0x9E, 0x6F, 0, 0x82, 0, 0x82, 0x9E, 0x83, 0, 0x83, 0x9E, 0x84, 0,
        0x84, 0x9E, 0x85, 0, 0x86, 0, 0x87, 0, 0x88, 0, 0x89, 0, 0x8A, 0, 0x8A, 0x9E, 0x8A, 0x9F, 0x8B, 0,
        0x8B, 0x9E, 0x8B, 0x9F, 0x8C, 0, 0x8C, 0x9E, 0x8C, 0x9F, 0x8D, 0, 0x8D, 0x9E, 0x8D, 0x9F, 0x8E, 0,
        0x8E, 0x9E, 0x8E, 0x9F, 0x8F, 0, 0x90, 0, 0x91, 0, 0x92, 0, 0x93, 0, 0x6C, 0, 0x94, 0, 0x6D, 0,
        0x95, 0, 0x6E, 0, 0x96, 0, 0x97, 0, 0x98, 0, 0x99, 0, 0x9A, 0, 0x9B, 0, 0x9C, 0, 0x9C, 0,
        0x72, 0, 0x74, 0, 0x66, 0, 0x9D, 0, 0x73, 0x9E];
    private const Z2HAN_MARKS = [0x3001 => 0xFF64, 0x3002 => 0xFF61, 0x300C => 0xFF62, 0x300D => 0xFF63, 0x309B => 0xFF9E,
        0x309C => 0xFF9F, 0x30FC => 0xFF70, 0x30FB => 0xFF65];

    public static function convert(int $c, int $next, bool &$consumed, int &$second, int $mode): int
    {
        if (($mode & 0x1) && $c >= 0x21 && $c <= 0x7D && $c !== 0x22 && $c !== 0x27 && $c !== 0x5C) {
            return $c + 0xFEE0;
        }
        if (($mode & 0x2) && (($c >= 0x41 && $c <= 0x5A) || ($c >= 0x61 && $c <= 0x7A))) {
            return $c + 0xFEE0;
        }
        if (($mode & 0x4) && $c >= 0x30 && $c <= 0x39) {
            return $c + 0xFEE0;
        }
        if (($mode & 0x8) && $c === 0x20) {
            return 0x3000;
        }
        if (($mode & 0x30) && $c >= 0xFF61 && $c <= 0xFF9F) {
            $t = ($mode & 0x10) ? self::H2KATA : self::H2HIRA;
            $k = $c - 0xFF60;
            if (($mode & 0x10000) && $next >= 0xFF61 && $next <= 0xFF9F) {
                if ($next === 0xFF9E && (($k >= 22 && $k <= 36) || ($k >= 42 && $k <= 46))) {
                    $consumed = true;
                    return 0x3001 + $t[$k];
                }
                if (($mode & 0x10) && $next === 0xFF9E && $k === 19) {
                    $consumed = true;
                    return 0x30F4;
                }
                if ($next === 0xFF9F && $k >= 42 && $k <= 46) {
                    $consumed = true;
                    return 0x3002 + $t[$k];
                }
            }
            return 0x3000 + $t[$k];
        }
        if ($mode & 0x40) {
            if ($c === 0x5C || $c === 0xA5) {
                return 0xFFE5;
            }
            if ($c === 0x7E || $c === 0x203E) {
                return 0xFFE3;
            }
            if ($c === 0x27) {
                return 0x2019;
            }
            if ($c === 0x22) {
                return 0x201D;
            }
        }
        if ($mode & 0xF00) {
            if (($mode & 0x100) && $c >= 0xFF01 && $c <= 0xFF5D && $c !== 0xFF02 && $c !== 0xFF07 && $c !== 0xFF3C) {
                return $c - 0xFEE0;
            }
            if (($mode & 0x200) && (($c >= 0xFF21 && $c <= 0xFF3A) || ($c >= 0xFF41 && $c <= 0xFF5A))) {
                return $c - 0xFEE0;
            }
            if (($mode & 0x400) && $c >= 0xFF10 && $c <= 0xFF19) {
                return $c - 0xFEE0;
            }
            if (($mode & 0x800) && $c === 0x3000) {
                return 0x20;
            }
            if (($mode & 0x100) && $c === 0x2212) {
                return 0x2D;
            }
        }
        if ($mode & 0x3000) {
            $k = -1;
            if (($mode & 0x1000) && $c >= 0x30A1 && $c <= 0x30F4) {
                $k = $c - 0x30A1;
            } elseif (($mode & 0x2000) && $c >= 0x3041 && $c <= 0x3093) {
                $k = $c - 0x3041;
            }
            if ($k >= 0) {
                if (self::Z2HAN[2 * $k + 1]) {
                    $second = 0xFF00 + self::Z2HAN[2 * $k + 1];
                }
                return 0xFF00 + self::Z2HAN[2 * $k];
            }
            if (isset(self::Z2HAN_MARKS[$c])) {
                return self::Z2HAN_MARKS[$c];
            }
        }
        if (($mode & 0x80) && (($c >= 0x3041 && $c <= 0x3093) || $c === 0x309D || $c === 0x309E)) {
            return $c + 0x60;
        }
        if (($mode & 0x8000) && (($c >= 0x30A1 && $c <= 0x30F3) || $c === 0x30FD || $c === 0x30FE)) {
            return $c - 0x60;
        }
        if ($mode & 0x4000) {
            if ($c === 0xFFE5 || $c === 0xFF3C) {
                return 0x5C;
            }
            if ($c === 0xFFE3 || $c === 0x203E) {
                return 0x7E;
            }
            if ($c === 0x2018 || $c === 0x2019) {
                return 0x27;
            }
            if ($c === 0x201C || $c === 0x201D) {
                return 0x22;
            }
        }
        return $c;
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
