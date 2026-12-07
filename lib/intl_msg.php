<?php
// phpn: MessageFormatter without ICU (docs/language/intl.md): ICU MessageFormat patterns with simple, number, date,
// time, spellout, ordinal, duration, plural, selectordinal, select and choice arguments; apostrophe quoting follows
// ICU's DOUBLE_OPTIONAL mode.

/** a MessageFormat pattern parsed into nodes: strings, ['#'], or argument arrays */
final class __IntlMsgParser
{
    private int $pos = 0;
    private int $len;
    /** argument name => type class (string, double, int64, date) */
    public array $types = [];
    public int $errCode = 0;
    public string $errMsg = '';

    public function __construct(private string $p)
    {
        $this->len = strlen($p);
    }

    /** @return ?array the nodes, null on a syntax error (errCode / errMsg) */
    public function parse(): ?array
    {
        try {
            $nodes = $this->message(0, false);
            if ($this->pos < $this->len) {
                throw new RuntimeException('', 65801);
            }
            return $nodes;
        } catch (RuntimeException $e) {
            $this->errCode = $e->getCode();
            $this->errMsg = $e->getMessage();
            return null;
        }
    }

    private function fail(int $code = 65799): never
    {
        $at = min($this->pos, $this->len);
        $msg = $code === 65799 ? sprintf('pattern syntax error (parse error at offset %d, after "%s", before or at "%s")', $at,
            substr($this->p, max(0, $at - 15), min(15, $at)), substr($this->p, $at, 15)) : '';
        throw new RuntimeException($msg, $code);
    }

    /**
     * message text up to an unmatched '}' (nested) or the end; $plural: '#' is the number; $choice: '|' ends the
     * message too
     */
    private function message(int $depth, bool $plural, bool $choice = false): array
    {
        $nodes = [];
        $lit = '';
        while ($this->pos < $this->len) {
            $c = $this->p[$this->pos];
            if ($c === "'") {
                $next = $this->p[$this->pos + 1] ?? '';
                if ($next === "'") {
                    $lit .= "'";
                    $this->pos += 2;
                    continue;
                }
                if ($next === '{' || $next === '}' || ($plural && $next === '#') || ($choice && $next === '|')) {
                    // quoted literal text up to the next single apostrophe
                    $this->pos++;
                    while ($this->pos < $this->len) {
                        $d = $this->p[$this->pos];
                        if ($d === "'") {
                            if (($this->p[$this->pos + 1] ?? '') === "'") {
                                $lit .= "'";
                                $this->pos += 2;
                                continue;
                            }
                            break;
                        }
                        $lit .= $d;
                        $this->pos++;
                    }
                    $this->pos++;
                    continue;
                }
                $lit .= "'";
                $this->pos++;
                continue;
            }
            if ($c === '{') {
                if ($lit !== '') {
                    $nodes[] = $lit;
                    $lit = '';
                }
                $this->pos++;
                $nodes[] = $this->argument($depth + 1);
                continue;
            }
            if ($c === '}') {
                if ($depth === 0) {
                    $this->fail(65801);
                }
                break;
            }
            if ($choice && $c === '|') {
                break;
            }
            if ($plural && $c === '#') {
                if ($lit !== '') {
                    $nodes[] = $lit;
                    $lit = '';
                }
                $nodes[] = ['#'];
                $this->pos++;
                continue;
            }
            $lit .= $c;
            $this->pos++;
        }
        if ($lit !== '') {
            $nodes[] = $lit;
        }
        return $nodes;
    }

    private function ws(): void
    {
        while ($this->pos < $this->len && strpos(" \t\r\n", $this->p[$this->pos]) !== false) {
            $this->pos++;
        }
    }

    private function word(): string
    {
        $this->ws();
        $s = $this->pos;
        while ($this->pos < $this->len && strpos(" \t\r\n{},|#'", $this->p[$this->pos]) === false) {
            $this->pos++;
        }
        return substr($this->p, $s, $this->pos - $s);
    }

    private function setType(string $name, string $type): void
    {
        if (isset($this->types[$name]) && $this->types[$name] !== $type) {
            $this->fail(65804);
        }
        $this->types[$name] = $type;
    }

    /** an argument after its '{' */
    private function argument(int $depth): array
    {
        $name = $this->word();
        if ($name === '') {
            $this->fail($this->pos >= $this->len ? 65801 : 65799);
        }
        $this->ws();
        if ($this->pos >= $this->len) {
            $this->fail(65801);
        }
        if ($this->p[$this->pos] === '}') {
            $this->pos++;
            $this->setType($name, 'string');
            return ['arg', $name, 'none', null];
        }
        if ($this->p[$this->pos] !== ',') {
            $this->fail();
        }
        $this->pos++;
        $type = strtolower($this->word());
        $this->ws();
        if ($this->pos >= $this->len) {
            $this->fail(65801);
        }
        $c = $this->p[$this->pos];
        switch ($type) {
            case 'number':
            case 'date':
            case 'time':
            case 'spellout':
            case 'ordinal':
            case 'duration':
                $style = null;
                if ($c === ',') {
                    $this->pos++;
                    $style = $this->styleText();
                } elseif ($c !== '}') {
                    $this->fail();
                }
                $this->pos++;
                $kw = $style === null ? '' : strtolower(trim($style));
                $class = match (true) {
                    $type === 'date' || $type === 'time' => 'date',
                    $type === 'number' && $kw === 'integer' => 'int64',
                    default => 'double',
                };
                $this->setType($name, $class);
                return ['arg', $name, $type, $style];
            case 'plural':
            case 'selectordinal':
            case 'select':
                if ($c !== ',') {
                    $this->fail();
                }
                $this->pos++;
                $this->setType($name, $type === 'select' ? 'string' : 'double');
                $offset = 0;
                $styleStart = $this->pos;
                $cases = [];
                while (true) {
                    $this->ws();
                    if ($this->pos >= $this->len) {
                        $this->pos = $styleStart;
                        $this->fail();
                    }
                    if ($this->p[$this->pos] === '}') {
                        $this->pos++;
                        break;
                    }
                    $sel = $this->word();
                    if ($type !== 'select' && str_starts_with($sel, 'offset:') && !$cases) {
                        $offset = (float)substr($sel, 7);
                        if ($sel === 'offset:') {
                            $offset = (float)$this->word();
                        }
                        continue;
                    }
                    if ($sel === '') {
                        $this->fail();
                    }
                    $this->ws();
                    if (($this->p[$this->pos] ?? '') !== '{') {
                        $this->fail();
                    }
                    $this->pos++;
                    if (isset($cases[$sel])) {
                        $this->fail(65805);
                    }
                    $cases[$sel] = $this->message($depth, $type !== 'select');
                    if (($this->p[$this->pos] ?? '') !== '}') {
                        $this->fail(65801);
                    }
                    $this->pos++;
                }
                if (!isset($cases['other'])) {
                    $this->fail(65807);
                }
                return ['arg', $name, $type, null, $cases, $offset];
            case 'choice':
                if ($c !== ',') {
                    $this->fail();
                }
                $this->pos++;
                $this->setType($name, 'double');
                $choices = [];
                while (true) {
                    $this->ws();
                    $s = $this->pos;
                    while ($this->pos < $this->len && strpos("#<\u{2264}", $this->p[$this->pos]) === false && $this->p[$this->pos] !== "\xE2") {
                        $this->pos++;
                    }
                    $num = trim(substr($this->p, $s, $this->pos - $s));
                    if ($this->pos >= $this->len) {
                        $this->fail(65801);
                    }
                    $strict = $this->p[$this->pos] === '<';
                    $this->pos += $this->p[$this->pos] === "\xE2" ? 3 : 1;
                    $limit = match ($num) {
                        "\u{221E}", 'inf', 'Infinity' => INF,
                        "-\u{221E}", '-inf' => -INF,
                        default => (float)$num,
                    };
                    $msg = $this->message($depth, false, true);
                    $choices[] = [$limit, $strict, $msg];
                    if ($this->pos >= $this->len) {
                        $this->fail(65801);
                    }
                    if ($this->p[$this->pos] === '|') {
                        $this->pos++;
                        continue;
                    }
                    $this->pos++;
                    break;
                }
                return ['arg', $name, 'choice', null, $choices];
        }
        $this->fail();
    }

    /** a number/date style up to its closing '}' (quotes kept out, nested braces kept) */
    private function styleText(): string
    {
        $s = '';
        $nest = 0;
        while ($this->pos < $this->len) {
            $c = $this->p[$this->pos];
            if ($c === "'") {
                $end = strpos($this->p, "'", $this->pos + 1);
                if ($end === false) {
                    $this->fail(65801);
                }
                $s .= substr($this->p, $this->pos, $end - $this->pos + 1);
                $this->pos = $end + 1;
                continue;
            }
            if ($c === '{') {
                $nest++;
            } elseif ($c === '}') {
                if ($nest === 0) {
                    return $s;
                }
                $nest--;
            }
            $s .= $c;
            $this->pos++;
        }
        $this->fail(65801);
    }
}

class MessageFormatter
{
    private string $locale = '';
    private string $pattern = '';
    private array $nodes = [];
    private array $types = [];
    private int $errCode = 0;
    private string $errMsg = 'U_ZERO_ERROR';

    public function __construct(string $locale, string $pattern)
    {
        $this->locale = $locale === '' ? __Intl::defaultLocale() : $locale;
        $err = $this->compile($pattern);
        if ($err !== null) {
            [$code, $msg] = $err;
            __Intl::error($code, $msg !== '' ? $msg : 'msgfmt_create: message formatter creation failed');
            throw new IntlException($msg !== '' ? $msg . ': ' . intl_error_name($code) : __Intl::$msg);
        }
        __Intl::ok();
    }

    public static function create(string $locale, string $pattern): ?MessageFormatter
    {
        try {
            return new MessageFormatter($locale, $pattern);
        } catch (IntlException) {
            if (str_starts_with(__Intl::$msg, 'pattern syntax error')) {
                __Intl::$msg = 'msgfmt_create: message formatter creation failed: ' . intl_error_name(__Intl::$code);
            }
            return null;
        }
    }

    /** null, or [error code, message] */
    private function compile(string $pattern): ?array
    {
        $p = new __IntlMsgParser($pattern);
        $nodes = $p->parse();
        if ($nodes === null) {
            return [$p->errCode, $p->errMsg];
        }
        $this->pattern = $pattern;
        $this->nodes = $nodes;
        $this->types = $p->types;
        return null;
    }

    private function setError(int $code, string $msg): void
    {
        $this->errCode = $code;
        $this->errMsg = $code === 0 ? 'U_ZERO_ERROR' : "$msg: " . intl_error_name($code);
        __Intl::$code = $code;
        __Intl::$msg = $this->errMsg;
    }

    public function format(array $values): string|false
    {
        $this->errCode = 0;
        $this->errMsg = 'U_ZERO_ERROR';
        __Intl::ok();
        return $this->render($this->nodes, $values, null);
    }

    public static function formatMessage(string $locale, string $pattern, array $values): string|false
    {
        try {
            $f = new MessageFormatter($locale, $pattern);
        } catch (IntlException) {
            __Intl::$msg = 'Creating message formatter failed: ' . intl_error_name(__Intl::$code);
            return false;
        }
        return $f->format($values);
    }

    /** @param ?array $num [value, offset] of the enclosing plural ('#') */
    private function render(array $nodes, array $values, ?array $num): string
    {
        $out = '';
        foreach ($nodes as $n) {
            if (is_string($n)) {
                $out .= $n;
                continue;
            }
            if ($n[0] === '#') {
                $out .= $num === null ? '#' : $this->number($num[0] - $num[1]);
                continue;
            }
            $out .= $this->arg($n, $values);
        }
        return $out;
    }

    private function lang(): string
    {
        return __IntlData::lang(__IntlData::resolve($this->locale));
    }

    private static function toDouble(mixed $v): int|float
    {
        if (is_int($v) || is_float($v)) {
            return $v;
        }
        if (is_bool($v)) {
            return (int)$v;
        }
        if (is_string($v) && is_numeric($v)) {
            return $v + 0;
        }
        if ($v instanceof DateTimeInterface) {
            return $v->getTimestamp() * 1000;
        }
        return 0;
    }

    private function number(int|float $v): string
    {
        $f = new NumberFormatter($this->locale, NumberFormatter::DECIMAL);
        if (is_float($v) && $v == floor($v) && abs($v) < 1e15) {
            $v = (int)$v;
        }
        return (string)$f->format($v);
    }

    private function arg(array $n, array $values): string
    {
        $name = $n[1];
        $key = ctype_digit($name) ? (int)$name : $name;
        if (!array_key_exists($key, $values) && !array_key_exists($name, $values)) {
            return '{' . $name . '}';
        }
        $v = array_key_exists($key, $values) ? $values[$key] : $values[$name];
        switch ($n[2]) {
            case 'none':
                if ($v instanceof DateTimeInterface) {
                    return (string)IntlDateFormatter::formatObject($v, [IntlDateFormatter::SHORT, IntlDateFormatter::SHORT], $this->locale);
                }
                return (string)$v;
            case 'number':
                return $this->formatNumber($v, $n[3]);
            case 'date':
            case 'time':
                return $this->formatDate($v, $n[2], $n[3]);
            case 'spellout':
            case 'ordinal':
            case 'duration':
                $style = ['spellout' => NumberFormatter::SPELLOUT, 'ordinal' => NumberFormatter::ORDINAL, 'duration' => NumberFormatter::DURATION][$n[2]];
                $f = new NumberFormatter($this->locale, $style);
                if ($n[3] !== null && trim($n[3]) !== '') {
                    @$f->setTextAttribute(NumberFormatter::DEFAULT_RULESET, trim($n[3]));
                }
                return (string)$f->format(self::toDouble($v));
            case 'plural':
            case 'selectordinal':
                $x = self::toDouble($v);
                $cases = $n[4];
                $offset = $n[5];
                $exact = '=' . (is_float($x) && $x == floor($x) && abs($x) < 1e15 ? (int)$x : $x);
                if (isset($cases[$exact])) {
                    return $this->render($cases[$exact], $values, [$x, $offset]);
                }
                foreach ($cases as $k => $msg) {
                    if (str_starts_with((string)$k, '=') && (float)substr((string)$k, 1) == $x) {
                        return $this->render($msg, $values, [$x, $offset]);
                    }
                }
                $rel = $x - $offset;
                // the plural category of the number as the decimal format shows it (1.0 -> 1, 1.5 -> 1.5)
                $shown = __IntlPlural::str(is_float($rel) && $rel == floor($rel) && abs($rel) < 1e15 ? (int)$rel : $rel);
                $cat = $n[2] === 'plural' ? __IntlPlural::cardinal($this->lang(), $shown) : __IntlPlural::ordinal($this->lang(), $shown);
                return $this->render($cases[$cat] ?? $cases['other'], $values, [$x, $offset]);
            case 'select':
                $s = (string)$v;
                return $this->render($n[4][$s] ?? $n[4]['other'], $values, null);
            case 'choice':
                $x = (float)self::toDouble($v);
                $pick = $n[4][0][2];
                foreach ($n[4] as [$limit, $strict, $msg]) {
                    if ($strict ? $x > $limit : $x >= $limit) {
                        $pick = $msg;
                    } else {
                        break;
                    }
                }
                return $this->render($pick, $values, null);
        }
        return '';
    }

    private function formatNumber(mixed $v, ?string $style): string
    {
        $kw = $style === null ? '' : strtolower(trim($style));
        $x = self::toDouble($v);
        switch ($kw) {
            case '':
                return (string)(new NumberFormatter($this->locale, NumberFormatter::DECIMAL))->format($x);
            case 'integer':
                $f = new NumberFormatter($this->locale, NumberFormatter::DECIMAL);
                $f->setAttribute(NumberFormatter::MAX_FRACTION_DIGITS, 0);
                return (string)$f->format((int)$x);
            case 'percent':
                return (string)(new NumberFormatter($this->locale, NumberFormatter::PERCENT))->format($x);
            case 'currency':
                return (string)(new NumberFormatter($this->locale, NumberFormatter::CURRENCY))->format($x);
        }
        if (str_starts_with(trim($style), '::')) {
            return $this->skeleton($x, trim(substr(trim($style), 2)));
        }
        $f = new NumberFormatter($this->locale, NumberFormatter::PATTERN_DECIMAL, $style);
        return (string)$f->format($x);
    }

    /** a small subset of ICU number skeletons: currency/XXX, percent, .00, .##, integer, group-off */
    private function skeleton(int|float $x, string $sk): string
    {
        $f = new NumberFormatter($this->locale, NumberFormatter::DECIMAL);
        $cur = null;
        $percent = false;
        foreach (preg_split('/\s+/', $sk) as $t) {
            if (str_starts_with($t, 'currency/')) {
                $cur = substr($t, 9);
                $f = new NumberFormatter($this->locale . '@currency=' . $cur, NumberFormatter::CURRENCY);
            } elseif ($t === 'percent' || $t === '%') {
                $percent = true;
                $f = new NumberFormatter($this->locale, NumberFormatter::PERCENT);
                $f->setAttribute(NumberFormatter::MULTIPLIER, 1);
                $f->setAttribute(NumberFormatter::MAX_FRACTION_DIGITS, 6);
            } elseif (preg_match('/^\.(0*)(#*)$/', $t, $m)) {
                $f->setAttribute(NumberFormatter::MIN_FRACTION_DIGITS, strlen($m[1]));
                $f->setAttribute(NumberFormatter::MAX_FRACTION_DIGITS, strlen($m[1]) + strlen($m[2]));
            } elseif ($t === 'integer' || $t === 'precision-integer') {
                $f->setAttribute(NumberFormatter::MAX_FRACTION_DIGITS, 0);
            } elseif ($t === 'group-off' || $t === ',_') {
                $f->setAttribute(NumberFormatter::GROUPING_USED, 0);
            } elseif ($t === 'percent' || $t === 'scale/100') {
                $f->setAttribute(NumberFormatter::MULTIPLIER, 100);
            }
        }
        return (string)$f->format($x);
    }

    private function formatDate(mixed $v, string $type, ?string $style): string
    {
        $ts = $v instanceof DateTimeInterface ? (float)$v->getTimestamp() : (float)self::toDouble($v);
        $kw = $style === null ? '' : strtolower(trim($style));
        $styles = ['short' => IntlDateFormatter::SHORT, 'medium' => IntlDateFormatter::MEDIUM, 'long' => IntlDateFormatter::LONG, 'full' => IntlDateFormatter::FULL];
        $zone = date_default_timezone_get();
        if ($kw === '' || isset($styles[$kw])) {
            $s = $kw === '' ? IntlDateFormatter::MEDIUM : $styles[$kw];
            $f = $type === 'date' ? new IntlDateFormatter($this->locale, $s, IntlDateFormatter::NONE, $zone)
                : new IntlDateFormatter($this->locale, IntlDateFormatter::NONE, $s, $zone);
        } else {
            $f = new IntlDateFormatter($this->locale, IntlDateFormatter::NONE, IntlDateFormatter::NONE, $zone, null, $style);
        }
        return (string)$f->format($ts);
    }

    public function parse(string $string): array|false
    {
        $this->errCode = 0;
        $this->errMsg = 'U_ZERO_ERROR';
        __Intl::ok();
        $r = $this->doParse($string);
        if ($r === null) {
            $this->setError(9, 'Parsing failed');
            return false;
        }
        return $r;
    }

    private function doParse(string $s): ?array
    {
        $pos = 0;
        $out = [];
        $n = count($this->nodes);
        for ($i = 0; $i < $n; $i++) {
            $node = $this->nodes[$i];
            if (is_string($node)) {
                if (substr($s, $pos, strlen($node)) !== $node) {
                    return null;
                }
                $pos += strlen($node);
                continue;
            }
            if ($node[0] !== 'arg') {
                return null;
            }
            $next = $this->nodes[$i + 1] ?? null;
            $end = is_string($next) ? strpos($s, $next, $pos) : strlen($s);
            if ($end === false) {
                return null;
            }
            $text = substr($s, $pos, $end - $pos);
            $key = ctype_digit($node[1]) ? (int)$node[1] : $node[1];
            if ($node[2] === 'none') {
                $out[$key] = $text;
            } elseif ($node[2] === 'number') {
                $f = new NumberFormatter($this->locale, NumberFormatter::DECIMAL);
                $v = $f->parse($text);
                if ($v === false) {
                    return null;
                }
                $out[$key] = $v == floor($v) && abs($v) < PHP_INT_MAX ? (int)$v : $v;
            } else {
                return null;
            }
            $pos = $end;
        }
        ksort($out);
        return $out;
    }

    public static function parseMessage(string $locale, string $pattern, string $message): array|false
    {
        try {
            $f = new MessageFormatter($locale, $pattern);
        } catch (IntlException) {
            return false;
        }
        return $f->parse($message);
    }

    public function setPattern(string $pattern): bool
    {
        $err = $this->compile($pattern);
        if ($err !== null) {
            $this->setError($err[0], 'msgfmt_set_pattern: Error setting symbol value');
            return false;
        }
        return true;
    }

    public function getPattern(): string|false
    {
        return $this->pattern;
    }

    public function getLocale(): string
    {
        return __Intl::canonicalize($this->locale);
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

function msgfmt_create(string $locale, string $pattern): ?MessageFormatter
{
    return MessageFormatter::create($locale, $pattern);
}

function msgfmt_format(MessageFormatter $formatter, array $values): string|false
{
    return $formatter->format($values);
}

function msgfmt_format_message(string $locale, string $pattern, array $values): string|false
{
    return MessageFormatter::formatMessage($locale, $pattern, $values);
}

function msgfmt_parse(MessageFormatter $formatter, string $string): array|false
{
    return $formatter->parse($string);
}

function msgfmt_parse_message(string $locale, string $pattern, string $message): array|false
{
    return MessageFormatter::parseMessage($locale, $pattern, $message);
}

function msgfmt_set_pattern(MessageFormatter $formatter, string $pattern): bool
{
    return $formatter->setPattern($pattern);
}

function msgfmt_get_pattern(MessageFormatter $formatter): string|false
{
    return $formatter->getPattern();
}

function msgfmt_get_locale(MessageFormatter $formatter): string
{
    return $formatter->getLocale();
}

function msgfmt_get_error_code(MessageFormatter $formatter): int
{
    return $formatter->getErrorCode();
}

function msgfmt_get_error_message(MessageFormatter $formatter): string
{
    return $formatter->getErrorMessage();
}
