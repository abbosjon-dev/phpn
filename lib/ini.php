<?php
// parse_ini_string() and parse_ini_file(): a port of PHP's INI scanner (Zend/zend_ini_scanner.l) and parser
// (Zend/zend_ini_parser.y) with the result building of ext/standard/basic_functions.c. Errors are reported as PHP's
// bison parser reports them ("syntax error, unexpected '=' in Unknown on line 2").

function parse_ini_string(string $ini_string, bool $process_sections = false, int $scanner_mode = INI_SCANNER_NORMAL): array|false
{
    if ($scanner_mode !== INI_SCANNER_NORMAL && $scanner_mode !== INI_SCANNER_RAW && $scanner_mode !== INI_SCANNER_TYPED) {
        __warn_caller('Invalid scanner mode');
        return false;
    }
    $r = __PhpnIni::parse($ini_string, $process_sections, $scanner_mode, null);
    if (is_string($r)) {
        __warn_caller($r);
        return false;
    }
    return $r;
}

function parse_ini_file(string $filename, bool $process_sections = false, int $scanner_mode = INI_SCANNER_NORMAL): array|false
{
    if ($filename === '') {
        throw new ValueError('parse_ini_file(): Argument #1 ($filename) must not be empty');
    }
    if (str_contains($filename, "\0")) {
        throw new ValueError('parse_ini_file(): Argument #1 ($filename) must not contain any null bytes');
    }
    $text = is_dir($filename) ? false : @file_get_contents($filename);
    if ($text === false) {
        __warn_caller('parse_ini_file(): Failed to open stream: No such file or directory');
        return false;
    }
    if ($scanner_mode !== INI_SCANNER_NORMAL && $scanner_mode !== INI_SCANNER_RAW && $scanner_mode !== INI_SCANNER_TYPED) {
        __warn_caller('Invalid scanner mode');
        return false;
    }
    $r = __PhpnIni::parse($text, $process_sections, $scanner_mode, $filename);
    if (is_string($r)) {
        __warn_caller($r);
        return false;
    }
    return $r;
}

/** @internal the INI scanner and parser */
final class __PhpnIni
{
    private const ST_INITIAL = 0, ST_OFFSET = 1, ST_SECTION_VALUE = 2, ST_VALUE = 3, ST_SECTION_RAW = 4, ST_DOUBLE_QUOTES = 5,
        ST_VAR_FALLBACK = 6, ST_VARNAME = 7, ST_RAW = 8;

    private const LABEL_CHAR = '[^=\n\r\t;&|^$~(){}!"[\]\x00]';
    private const NEWLINE = '(?:\r\n|\r|\n)';
    private const CONSTANT = '[a-zA-Z_][a-zA-Z0-9_]*';
    private const NUMBER = '(?:[0-9]*\.[0-9]+|[0-9]+\.[0-9]*|-?[0-9]+)';
    private const LITERAL_DOLLAR = '\$(?:[^{\x00]|\\\\[\s\S])';

    private string $s;
    private int $len;
    private int $pos = 0;
    private int $state = self::ST_INITIAL;
    private array $stack = [];
    public int $lineno = 1;
    private int $mode;
    /** @var ?array{0: string, 1: mixed, 2: bool} the lookahead token: [type, value, number flag] */
    private ?array $la = null;

    /** @return array|string the result, or the warning of a syntax error */
    public static function parse(string $text, bool $sections, int $mode, ?string $file): array|string
    {
        $p = new self();
        $p->s = $text . str_repeat("\0", 4);
        $p->len = strlen($text);
        $p->mode = $mode;
        if (str_starts_with($text, "\xEF\xBB\xBF") && $p->len > 3) {
            $p->pos = 3;
        }
        $out = [];
        $section = null;
        try {
            $p->statements(function (int $kind, $name, $value, $offset) use (&$out, &$section, $sections) {
                if ($kind === 0) { // section
                    if ($sections) {
                        $out[$name] = [];
                        $section = $name;
                    }
                    return;
                }
                if ($sections && $section !== null) {
                    self::entry($out[$section], $kind, $name, $value, $offset);
                } else {
                    self::entry($out, $kind, $name, $value, $offset);
                }
            });
        } catch (__PhpnIniError $e) {
            return $e->getMessage() . ' in ' . ($file ?? 'Unknown') . ' on line ' . $p->lineno . "\n";
        }
        return $out;
    }

    private static function entry(array &$arr, int $kind, string $name, mixed $value, ?string $offset): void
    {
        if ($kind === 1) {
            $arr[$name] = $value;
            return;
        }
        // x[a]=b: x is an integer key when it looks like one (but not "0..." with more digits)
        $key = $name;
        if (!(strlen($name) > 1 && $name[0] === '0') && preg_match('/^\s*[+-]?\d+$/', $name) && is_int($name + 0)) {
            $key = (int)$name;
        }
        if (!isset($arr[$key]) || !is_array($arr[$key])) {
            $arr[$key] = [];
        }
        if ($offset === null || $offset === '') {
            $arr[$key][] = $value;
        } else {
            $arr[$key][$offset] = $value;
        }
    }

    // ---- scanner ----

    private function push(int $st): void
    {
        $this->stack[] = $this->state;
        $this->state = $st;
    }

    private function pop(): void
    {
        $this->state = array_pop($this->stack) ?? self::ST_INITIAL;
    }

    /** the rules of a state: [regex, action name] in the order of zend_ini_scanner.l */
    private function rules(int $st): array
    {
        static $cache = [];
        if (isset($cache[$st])) {
            return $cache[$st];
        }
        $L = self::LABEL_CHAR;
        $NL = self::NEWLINE;
        $all = [
            ['\[', 'section', [self::ST_INITIAL]],
            ["'[^']+'", 'squote', [self::ST_VALUE, self::ST_SECTION_VALUE, self::ST_OFFSET]],
            ["\\][ \\t]*$NL?", 'section_end', [self::ST_SECTION_RAW, self::ST_SECTION_VALUE]],
            ["$L+\\[[ \\t]*", 'offset', [self::ST_INITIAL]],
            ['[ \t]*\]', 'offset_end', [self::ST_OFFSET]],
            ['\$\{', 'dollar_curly', [self::ST_DOUBLE_QUOTES, self::ST_SECTION_VALUE, self::ST_VALUE, self::ST_OFFSET, self::ST_VAR_FALLBACK]],
            [':-', 'fallback', [self::ST_VARNAME]],
            [$L, 'varname', [self::ST_VARNAME]],
            ['\}', 'var_end', [self::ST_VARNAME, self::ST_VAR_FALLBACK]],
            ['(?i:true|on|yes)[ \t]*', 'true', [self::ST_INITIAL, self::ST_VALUE]],
            ['(?i:false|off|none|no)[ \t]*', 'false', [self::ST_INITIAL, self::ST_VALUE]],
            ['(?i:null)[ \t]*', 'null', [self::ST_INITIAL, self::ST_VALUE]],
            ["$L+", 'label', [self::ST_INITIAL]],
            ['[ \t]*=[ \t]*', 'equals', [self::ST_INITIAL]],
            ['[^\n\r;\x00]', 'raw', [self::ST_RAW]],
            ['[^\]\n\r]+', 'section_raw', [self::ST_SECTION_RAW]],
            ["[ \\t]*$NL", 'eol', [self::ST_VALUE, self::ST_RAW]],
            [self::CONSTANT, 'constant', [self::ST_SECTION_VALUE, self::ST_VALUE, self::ST_VAR_FALLBACK, self::ST_OFFSET]],
            [self::NUMBER, 'number', [self::ST_SECTION_VALUE, self::ST_VALUE, self::ST_VAR_FALLBACK, self::ST_OFFSET]],
            ['[:,.[\]"\'()&|^+\-\/*=%$!~<>?@{}]', 'token', [self::ST_INITIAL]],
            ['[&|^~()!][ \t]*', 'operator', [self::ST_VALUE]],
            ['=', 'value_equals', [self::ST_VALUE]],
            ['(?:[^$= \t\n\r;&|^~()!"\'\x00]|' . self::LITERAL_DOLLAR . ')+', 'string', [self::ST_VALUE]],
            ['(?:[^$\n\r;"\'}\\\\]|\\\\[\s\S]|' . self::LITERAL_DOLLAR . ')+', 'string', [self::ST_VAR_FALLBACK]],
            ['(?:[^$\n\r;"\'\]\\\\]|\\\\[\s\S]|' . self::LITERAL_DOLLAR . ')+', 'string', [self::ST_SECTION_VALUE, self::ST_OFFSET]],
            ['[ \t]*"', 'dquote', [self::ST_SECTION_VALUE, self::ST_VALUE, self::ST_VAR_FALLBACK, self::ST_OFFSET]],
            ['"[ \t]*', 'dquote_end', [self::ST_DOUBLE_QUOTES]],
            ['[\s\S]', 'quoted', [self::ST_DOUBLE_QUOTES]],
            ['[ \t]+', 'whitespace', [self::ST_SECTION_VALUE, self::ST_VALUE, self::ST_OFFSET, self::ST_VAR_FALLBACK]],
            ['[ \t]+', 'skip', [self::ST_INITIAL, self::ST_RAW]],
            ["[ \\t]*$NL", 'eol', [self::ST_INITIAL]],
            ["[ \\t]*;[^\\r\\n]*(?:$NL|\\z)", 'comment', [self::ST_INITIAL, self::ST_VALUE, self::ST_RAW]],
            ['[\s\S]', 'value_end', [self::ST_VALUE, self::ST_RAW]],
            ['[\s\S]', 'end', [self::ST_INITIAL, self::ST_OFFSET, self::ST_SECTION_VALUE, self::ST_SECTION_RAW, self::ST_DOUBLE_QUOTES,
                self::ST_VAR_FALLBACK, self::ST_VARNAME, self::ST_RAW, self::ST_VALUE]],
        ];
        $r = [];
        foreach ($all as [$re, $act, $states]) {
            if (in_array($st, $states, true)) {
                $r[] = ['/\G' . $re . '/', $act];
            }
        }
        return $cache[$st] = $r;
    }

    private static function trim(string $t, string $extra = ''): string
    {
        return rtrim(ltrim($t, " \t"), " \t\r\n" . $extra);
    }

    /** the next token: [type, value, number flag] */
    private function lex(): array
    {
        restart:
        if ($this->pos >= $this->len) {
            if ($this->state === self::ST_VALUE || $this->state === self::ST_RAW) {
                $this->state = self::ST_INITIAL;
                return ['END_OF_LINE', '', false];
            }
            return ['END', null, false];
        }
        $best = null;
        $bestLen = -1;
        foreach ($this->rules($this->state) as [$re, $act]) {
            if (preg_match($re, $this->s, $m, 0, $this->pos)) {
                $n = min(strlen($m[0]), $this->len - $this->pos);
                if ($n > $bestLen) {
                    $best = $act;
                    $bestLen = $n;
                }
            }
        }
        $start = $this->pos;
        $text = substr($this->s, $start, $bestLen);
        $this->pos += $bestLen;
        $typed = $this->mode === INI_SCANNER_TYPED && ($this->state === self::ST_VALUE || $this->state === self::ST_RAW);
        switch ($best) {
            case 'section':
                $this->state = $this->mode === INI_SCANNER_RAW ? self::ST_SECTION_RAW : self::ST_SECTION_VALUE;
                return ['TC_SECTION', '[', false];
            case 'squote':
                return ['TC_RAW', substr($text, 1, -1), false];
            case 'section_end':
                $this->state = self::ST_INITIAL;
                $this->lineno++;
                return [']', ']', false];
            case 'offset':
                $this->state = self::ST_OFFSET;
                return ['TC_OFFSET', self::trim($text, '['), false];
            case 'offset_end':
                $this->state = self::ST_INITIAL;
                return [']', ']', false];
            case 'dollar_curly':
                $this->push(self::ST_VARNAME);
                return ['TC_DOLLAR_CURLY', '${', false];
            case 'fallback':
                $this->pop();
                $this->push(self::ST_VAR_FALLBACK);
                return ['TC_FALLBACK', ':-', false];
            case 'varname':
                if (substr($this->s, $this->pos, 2) === ':-') {
                    $this->pos++;
                    $this->pop();
                    $this->push(self::ST_VAR_FALLBACK);
                    return ['TC_FALLBACK', ':-', false];
                }
                while ($this->pos < $this->len) {
                    $c = $this->s[$this->pos++];
                    if (strpbrk($c, "=\n\r\t;&|^\$~(){}!\"[]") !== false || ($c === ':' && ($this->s[$this->pos] ?? '') === '-')) {
                        $this->pos--;
                        break;
                    }
                }
                return ['TC_VARNAME', self::trim(substr($this->s, $start, $this->pos - $start)), false];
            case 'var_end':
                $this->pop();
                return ['}', '}', false];
            case 'true':
                return ['BOOL_TRUE', $typed ? true : '1', false];
            case 'false':
                return ['BOOL_FALSE', $typed ? false : '', false];
            case 'null':
                return ['NULL_NULL', $typed ? null : '', false];
            case 'label':
                return ['TC_LABEL', self::trim($text), false];
            case 'equals':
                $this->state = $this->mode === INI_SCANNER_RAW ? self::ST_RAW : self::ST_VALUE;
                return ['=', '=', false];
            case 'raw':
                $sc = null;
                while ($this->pos < $this->len) {
                    $c = $this->s[$this->pos];
                    if ($c === "\n" || $c === "\r") {
                        break;
                    }
                    if ($c === ';') {
                        $sc ??= $this->pos;
                    } elseif ($c === '"' && $this->s[$start] === '"') {
                        $sc = null;
                    }
                    $this->pos++;
                }
                $v = substr($this->s, $start, ($sc ?? $this->pos) - $start);
                $v = self::trim($v);
                if (strlen($v) > 1 && $v[0] === '"' && $v[-1] === '"') {
                    $v = substr($v, 1, -1);
                }
                return ['TC_RAW', $v, false];
            case 'section_raw':
                return ['TC_RAW', $text, false];
            case 'eol':
                $this->state = self::ST_INITIAL;
                $this->lineno++;
                return ['END_OF_LINE', '', false];
            case 'constant':
                return ['TC_CONSTANT', $text, false];
            case 'number':
                return ['TC_NUMBER', $text, false];
            case 'token':
                return [$text, $text, false];
            case 'operator':
                return [$text[0], $text[0], false];
            case 'value_equals':
                $this->pos = $start;
                $this->state = self::ST_INITIAL;
                return ['END_OF_LINE', '', false];
            case 'string':
                return ['TC_STRING', $text, false];
            case 'dquote':
                $this->push(self::ST_DOUBLE_QUOTES);
                return ['"', '"', false];
            case 'dquote_end':
                $this->pop();
                return ['"', '"', false];
            case 'quoted':
                $p = $start;
                while ($p < $this->len) {
                    $c = $this->s[$p++];
                    if ($c === '"') {
                        $p--;
                        break;
                    }
                    if ($c === '$' && $p < $this->len && $this->s[$p] === '{') {
                        $p--;
                        break;
                    }
                    if ($c === '\\' && $p < $this->len) {
                        $e = $this->s[$p++];
                        if ($e === '"' && ($p >= $this->len || $this->s[$p] === "\n" || $this->s[$p] === "\r")) {
                            $p--;
                            break;
                        }
                    }
                }
                $this->pos = $p;
                return ['TC_QUOTED_STRING', $this->unescape(substr($this->s, $start, $p - $start)), false];
            case 'whitespace':
                return ['TC_WHITESPACE', $text, false];
            case 'skip':
                goto restart;
            case 'comment':
                $this->state = self::ST_INITIAL;
                $this->lineno++;
                return ['END_OF_LINE', '', false];
            case 'value_end':
                $this->state = self::ST_INITIAL;
                return ['END_OF_LINE', '', false];
            default:
                return ['END', null, false];
        }
    }

    /** zend_ini_escape_string() for '"' (counts the lines it spans) */
    private function unescape(string $t): string
    {
        $out = '';
        $n = strlen($t);
        for ($i = 0; $i < $n; $i++) {
            $c = $t[$i];
            if ($c === '\\') {
                $i++;
                if ($i >= $n) {
                    $out .= '\\';
                    continue;
                }
                $c = $t[$i];
                $out .= ($c === '"' || $c === '\\' || $c === '$') ? $c : '\\' . $c;
            } else {
                $out .= $c;
            }
            if ($c === "\n" || ($c === "\r" && ($t[$i + 1] ?? '') !== "\n")) {
                $this->lineno++;
            }
        }
        return $out;
    }

    // ---- parser ----

    private function peek(): array
    {
        return $this->la ??= $this->lex();
    }

    private function next(): array
    {
        $t = $this->peek();
        $this->la = null;
        return $t;
    }

    private static function tokName(string $t): string
    {
        if ($t === 'END') {
            return 'end of file';
        }
        return strlen($t) === 1 ? "'$t'" : $t;
    }

    /** @param string[] $expected */
    private function fail(array $tok, array $expected = []): never
    {
        $msg = 'syntax error, unexpected ' . self::tokName($tok[0]);
        if ($expected && count($expected) <= 4) {
            $msg .= ', expecting ' . implode(' or ', array_map(self::tokName(...), $expected));
        }
        throw new __PhpnIniError($msg);
    }

    private function expect(string $type): array
    {
        $t = $this->next();
        if ($t[0] !== $type) {
            $this->fail($t, [$type]);
        }
        return $t;
    }

    private function statements(callable $cb): void
    {
        while (true) {
            $t = $this->next();
            switch ($t[0]) {
                case 'END':
                    return;
                case 'END_OF_LINE':
                    break;
                case 'TC_SECTION':
                    $v = self::isStart($this->peek()[0]) ? $this->stringList(true)[0] : '';
                    $this->expect(']');
                    $cb(0, (string)$v, null, null);
                    break;
                case 'TC_LABEL':
                    if ($this->peek()[0] === '=') {
                        $this->next();
                        $cb(1, $t[1], $this->stringOrValue(), null);
                    }
                    break;
                case 'TC_OFFSET':
                    $off = self::isStart($this->peek()[0]) ? (string)$this->stringList(false)[0] : '';
                    $this->expect(']');
                    $this->expect('=');
                    $cb(2, $t[1], $this->stringOrValue(), $off);
                    break;
                default:
                    $this->fail($t);
            }
        }
    }

    private static function isStart(string $type): bool
    {
        return in_array($type, ['TC_DOLLAR_CURLY', 'TC_CONSTANT', 'TC_RAW', 'TC_NUMBER', 'TC_STRING', 'TC_WHITESPACE', '"'], true);
    }

    private function stringOrValue(): mixed
    {
        $t = $this->peek();
        if (in_array($t[0], ['BOOL_TRUE', 'BOOL_FALSE', 'NULL_NULL', 'END_OF_LINE'], true)) {
            $this->next();
            return $t[1];
        }
        [$v, $num] = $this->expr();
        if ($this->mode === INI_SCANNER_TYPED && $num && is_string($v) && is_numeric($v)
            && !preg_match('/^\s|\s$/', $v) && !is_infinite((float)$v)) {
            return $v + 0;
        }
        return $v;
    }

    /** @return array{0: mixed, 1: bool} */
    private function expr(): array
    {
        $left = $this->unary();
        while (in_array($op = $this->peek()[0], ['|', '&', '^'], true)) {
            $this->next();
            $right = $this->unary();
            $left = [$this->op($op, $left[0], $right[0]), false];
        }
        return $left;
    }

    private function unary(): array
    {
        $t = $this->peek();
        if ($t[0] === '~' || $t[0] === '!') {
            $this->next();
            return [$this->op($t[0], $this->unary()[0], null), false];
        }
        if ($t[0] === '(') {
            $this->next();
            $e = $this->expr();
            $t = $this->next();
            if ($t[0] !== ')') {
                $this->fail($t, ['^', '|', '&', ')']);
            }
            return $e;
        }
        if (!self::isStart($t[0])) {
            $this->next();
            $this->fail($t);
        }
        return $this->stringList(false);
    }

    private static function intVal(mixed $v): int
    {
        if (is_int($v)) {
            return $v;
        }
        if (is_float($v)) {
            return (int)$v;
        }
        // C atoi(): leading whitespace, a sign and digits
        return preg_match('/^[ \t\n\v\f\r]*([+-]?\d+)/', (string)$v, $m) ? (int)$m[1] : 0;
    }

    private function op(string $op, mixed $a, mixed $b): int|string
    {
        $x = self::intVal($a);
        $y = $b === null ? 0 : self::intVal($b);
        $r = match ($op) {
            '|' => $x | $y,
            '&' => $x & $y,
            '^' => $x ^ $y,
            '~' => ~$x,
            '!' => (int)!$x,
        };
        $r = ($r & 0xFFFFFFFF) >= 0x80000000 ? ($r & 0xFFFFFFFF) - 0x100000000 : ($r & 0xFFFFFFFF); // a C int
        return $this->mode === INI_SCANNER_TYPED ? $r : (string)$r;
    }

    /**
     * var_string_list (constants resolved) or var_string_list_section ($section: constants as written)
     * @return array{0: string, 1: bool} the value and whether its first part was a number
     */
    private function stringList(bool $section): array
    {
        $out = null;
        $num = false;
        while (self::isStart($this->peek()[0])) {
            $t = $this->next();
            switch ($t[0]) {
                case 'TC_DOLLAR_CURLY':
                    $v = $this->varRef();
                    break;
                case '"':
                    $v = '';
                    while (true) {
                        $q = $this->next();
                        if ($q[0] === '"') {
                            break;
                        }
                        if ($q[0] === 'TC_DOLLAR_CURLY') {
                            $v .= $this->varRef();
                        } elseif ($q[0] === 'TC_QUOTED_STRING') {
                            $v .= $q[1];
                        } else {
                            $this->fail($q, ['TC_DOLLAR_CURLY', 'TC_QUOTED_STRING', '"']);
                        }
                    }
                    break;
                case 'TC_CONSTANT':
                    $v = $t[1];
                    if (!$section && !str_contains($v, ':') && defined($v)) {
                        $c = constant($v);
                        $v = is_bool($c) ? ($c ? '1' : '') : (string)$c;
                    }
                    break;
                case 'TC_NUMBER':
                    $v = $t[1];
                    if ($out === null && !$section) {
                        $num = true;
                    }
                    break;
                default:
                    $v = $t[1];
            }
            $out = $out === null ? $v : $out . $v;
        }
        return [$out ?? '', $num];
    }

    private function varRef(): string
    {
        $name = $this->next();
        if ($name[0] !== 'TC_VARNAME') {
            $this->fail($name, ['TC_VARNAME']);
        }
        $t = $this->next();
        $fallback = null;
        if ($t[0] === 'TC_FALLBACK') {
            $fallback = self::isStart($this->peek()[0]) ? (string)$this->stringList(false)[0] : '';
            $t = $this->next();
            if ($t[0] !== '}') {
                $this->fail($t, ['}']);
            }
        } elseif ($t[0] !== '}') {
            $this->fail($t, ['TC_FALLBACK', '}']);
        }
        $env = getenv($name[1]);
        if ($env !== false) {
            return $env;
        }
        return $fallback ?? '';
    }
}

/** @internal */
final class __PhpnIniError extends Exception
{
}
