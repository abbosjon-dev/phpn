<?php

declare(strict_types=1);

namespace Phpn;

final class Token
{
    public function __construct(
        public readonly string $type,   // ident, var, int, float, string, interp, op, inline_html, eof
        public readonly mixed $value,
        public readonly int $line,
        public readonly int $col = 0,
    ) {
    }

    /** source text of the attribute groups (#[...]) right before this token, without the #[ ] (PHP 8.4+ uses some) */
    public array $attrs = [];
    /** the line each of $attrs starts on */
    public array $attrLines = [];

    /** keywords PHP's parser names as `token "..."` in syntax errors */
    private const KEYWORDS = [
        'abstract', 'and', 'array', 'as', 'break', 'callable', 'case', 'catch', 'class', 'clone', 'const', 'continue',
        'declare', 'default', 'do', 'echo', 'else', 'elseif', 'empty', 'enddeclare', 'endfor', 'endforeach', 'endif',
        'endswitch', 'endwhile', 'eval', 'exit', 'die', 'extends', 'final', 'finally', 'fn', 'for', 'foreach', 'function',
        'global', 'goto', 'if', 'implements', 'include', 'include_once', 'instanceof', 'insteadof', 'interface', 'isset',
        'list', 'match', 'namespace', 'new', 'or', 'print', 'private', 'protected', 'public', 'readonly', 'require',
        'require_once', 'return', 'static', 'switch', 'throw', 'trait', 'try', 'unset', 'use', 'var', 'while', 'xor',
        'yield', '__class__', '__dir__', '__file__', '__function__', '__line__', '__method__', '__namespace__',
        '__trait__', '__property__', '__halt_compiler',
    ];

    /** a reserved word: not a function, constant or goto label name */
    public static function isKeyword(string $v): bool
    {
        return in_array(strtolower($v), self::KEYWORDS, true);
    }

    /** a keyword as PHP names its token: lowercase, magic constants in capitals, die as exit (both are T_EXIT) */
    private static function keywordName(string $v): string
    {
        $lc = strtolower($v);
        return match (true) {
            $lc === 'die' => 'exit',
            str_starts_with($lc, '__') && str_ends_with($lc, '__') => strtoupper($lc),
            default => $lc,
        };
    }

    /** the token as PHP's syntax errors name it: identifier "foo", variable "$x", integer "1", token "," */
    public function describe(): string
    {
        $v = is_scalar($this->value) ? (string)$this->value : '';
        return match ($this->type) {
            'eof' => 'end of file',
            'var' => 'variable "$' . $v . '"',
            'interp' => 'token """',
            'int' => 'integer "' . $v . '"',
            'float' => 'floating-point number "' . $v . '"',
            'string' => 'double-quoted string "' . $v . '"',
            'ident' => match (true) {
                self::isKeyword($v) => 'token "' . self::keywordName($v) . '"',
                str_starts_with($v, '\\') => 'fully qualified name "' . $v . '"',
                str_contains($v, '\\') => 'namespaced name "' . $v . '"',
                default => 'identifier "' . $v . '"',
            },
            'op' => 'token "' . $v . '"',
            default => '"' . ($v !== '' ? $v : $this->type) . '"',
        };
    }
}

final class CompileError extends \RuntimeException
{
    public function __construct(
        string $message,
        public readonly string $srcFile = '',
        public readonly int $srcLine = 0,
        public readonly int $srcCol = 0,
        public readonly string $hint = '',
    ) {
        parent::__construct($message);
    }

    /** Error message + source line and a ^ marker (rustc/clang style) */
    public function pretty(bool $color = false): string
    {
        [$red, $blue, $bold, $cyan, $off] = $color ? ["\e[31m", "\e[34m", "\e[1m", "\e[36m", "\e[0m"] : ['', '', '', '', ''];
        $out = "{$bold}{$red}error{$off}{$bold}: {$this->getMessage()}{$off}\n";
        if ($this->srcFile === '') {
            return rtrim($out);
        }
        $out .= "  {$blue}-->{$off} {$this->srcFile}" . ($this->srcLine ? ":{$this->srcLine}" . ($this->srcCol ? ":{$this->srcCol}" : '') : '') . "\n";
        $lines = $this->srcLine > 0 && is_file($this->srcFile) ? file($this->srcFile, FILE_IGNORE_NEW_LINES) : false;
        if ($lines !== false && isset($lines[$this->srcLine - 1])) {
            $w = strlen((string)$this->srcLine);
            $pad = str_repeat(' ', $w);
            $text = str_replace("\t", '    ', $lines[$this->srcLine - 1]);
            [$from, $len] = $this->span($text);
            $out .= "{$blue}{$pad} |{$off}\n";
            if ($this->srcLine > 1 && trim($lines[$this->srcLine - 2]) !== '') {
                $out .= $blue . str_pad((string)($this->srcLine - 1), $w, ' ', STR_PAD_LEFT) . " |{$off} " . str_replace("\t", '    ', $lines[$this->srcLine - 2]) . "\n";
            }
            $out .= "{$blue}{$this->srcLine} |{$off} $text\n";
            $out .= "{$blue}{$pad} |{$off} " . str_repeat(' ', $from) . $red . $bold . '^' . str_repeat('~', max(0, $len - 1)) . $off . "\n";
        }
        if ($this->hint !== '') {
            $out .= "{$blue}{$pad} ={$off} {$cyan}help{$off}: {$this->hint}\n";
        }
        return rtrim($out);
    }

    /** @return array{0: int, 1: int} 1-based [column, length] (for editors) */
    public function columnSpan(): array
    {
        $lines = $this->srcLine > 0 && is_file($this->srcFile) ? file($this->srcFile, FILE_IGNORE_NEW_LINES) : false;
        if ($lines === false || !isset($lines[$this->srcLine - 1])) {
            return [$this->srcCol, 1];
        }
        [$from, $len] = $this->span($lines[$this->srcLine - 1]);
        return [$from + 1, $len];
    }

    /** Which part of the line to mark: the token at the column if known, otherwise the name from the message */
    private function span(string $text): array
    {
        if ($this->srcCol > 0) {
            $from = $this->srcCol - 1;
            preg_match('/^(\$?[A-Za-z_\\\\][\w\\\\]*|\S)/', substr($text, $from), $m);
            return [$from, strlen($m[1] ?? 'x')];
        }
        if (preg_match_all('/"([^"]+)"|\b([A-Za-z_][\w\\\\]*)\(\)|(\$\w+)/', $this->getMessage(), $mm, PREG_SET_ORDER)) {
            foreach ($mm as $m) {
                $name = $m[3] ?? '' ?: ($m[2] ?? '' ?: $m[1]);
                $short = ltrim(strrchr('\\' . $name, '\\'), '\\');
                foreach ([$name, $short] as $n) {
                    if ($n !== '' && preg_match('/(?<![\w$])' . preg_quote($n, '/') . '(?!\w)/i', $text, $pm, PREG_OFFSET_CAPTURE)) {
                        return [$pm[0][1], strlen($n)];
                    }
                }
            }
        }
        $trim = ltrim($text);
        return [strlen($text) - strlen($trim), max(1, strlen(rtrim($trim)))];
    }
}

/**
 * Splits PHP source code into tokens.
 * Supported: <?php / <?= / ?>, comments, numbers (hex/oct/bin, _),
 * '...' and "..." strings (with interpolation), heredoc/nowdoc.
 */
final class Lexer
{
    private const OPS3 = ['<<=', '>>=', '**=', '...', '<=>', '===', '!==', '??=', '?->'];
    private const OPS2 = ['==', '!=', '<>', '<=', '>=', '&&', '||', '++', '--', '+=', '-=', '*=', '/=', '.=', '%=',
        '&=', '|=', '^=', '->', '=>', '::', '??', '**', '<<', '>>', '|>'];
    private const OPS1 = '+-*/%.=<>!()[]{},;?:&|^~@';

    /** @var list<array{string, int, string}> deprecations PHP reports while it compiles: [file, line, message] */
    public static array $deprecations = [];

    private int $pos = 0;
    /** __halt_compiler(): the byte offset of the data after it */
    private ?int $haltOffset = null;
    private int $line;
    private int $len;
    /** @var Token[] */
    private array $tokens = [];

    public function __construct(
        private readonly string $src,
        private readonly string $file,
        private readonly bool $startInCode = false,
        int $line = 1,
    ) {
        $this->len = strlen($src);
        $this->line = $line;
    }

    /** @return Token[] */
    public function tokenize(): array
    {
        if (!$this->startInCode) {
            if (str_starts_with($this->src, '#!')) {
                // a shebang line (#!/usr/bin/env php) is not output
                $nl = strpos($this->src, "\n");
                $this->pos = $nl === false ? $this->len : $nl + 1;
                $this->line++;
            }
            $this->lexHtml();
        }
        while ($this->pos < $this->len) {
            $this->lexCode();
        }
        $this->tokens[] = new Token('eof', null, $this->line);
        if ($this->haltOffset !== null) {
            foreach ($this->tokens as $i => $t) {
                if ($t->type === 'ident' && ($t->value === '__COMPILER_HALT_OFFSET__' || $t->value === '\\__COMPILER_HALT_OFFSET__')) {
                    $this->tokens[$i] = new Token('int', $this->haltOffset, $t->line, $t->col);
                }
            }
        }
        return $this->tokens;
    }

    private int $tokStart = 0;

    private function error(string $msg): never
    {
        throw new CompileError($msg, $this->file, $this->line, $this->colOf($this->pos));
    }

    private function colOf(int $pos): int
    {
        $nl = $pos > 0 ? strrpos($this->src, "\n", $pos - $this->len - 1) : false;
        return $nl === false ? $pos + 1 : $pos - $nl;
    }

    /** @var string[] attribute groups waiting for the next token */
    private array $pendingAttrs = [];
    private array $pendingAttrLines = [];

    private function push(string $type, mixed $value, ?int $line = null): void
    {
        $tok = new Token($type, $value, $line ?? $this->line, $line === null || $line === $this->line ? $this->colOf($this->tokStart) : 0);
        if ($this->pendingAttrs) {
            $tok->attrs = $this->pendingAttrs;
            $tok->attrLines = $this->pendingAttrLines;
            $this->pendingAttrs = $this->pendingAttrLines = [];
        }
        $this->tokens[] = $tok;
    }

    /** HTML mode: text up to <?php becomes inline_html */
    private function lexHtml(): void
    {
        $start = $this->pos;
        $p = stripos($this->src, '<?', $this->pos);
        while ($p !== false) {
            if (strncasecmp(substr($this->src, $p, 5), '<?php', 5) === 0 || substr($this->src, $p, 3) === '<?=') {
                break;
            }
            $p = stripos($this->src, '<?', $p + 2);
        }
        $end = $p === false ? $this->len : $p;
        if ($end > $start) {
            $text = substr($this->src, $start, $end - $start);
            $this->push('inline_html', $text);
            $this->line += substr_count($text, "\n");
        }
        if ($p === false) {
            $this->pos = $this->len;
            return;
        }
        if (substr($this->src, $p, 3) === '<?=') {
            $this->pos = $p + 3;
            $this->push('ident', 'echo');
        } else {
            $this->pos = $p + 5;
        }
    }

    private function lexCode(): void
    {
        $s = $this->src;
        $c = $s[$this->pos];
        $this->tokStart = $this->pos;

        // whitespace
        if ($c === "\n") {
            $this->line++;
            $this->pos++;
            return;
        }
        if ($c === ' ' || $c === "\t" || $c === "\r") {
            $this->pos++;
            return;
        }

        // comments
        if ($c === '#' || ($c === '/' && ($s[$this->pos + 1] ?? '') === '/')) {
            if ($c === '#' && ($s[$this->pos + 1] ?? '') === '[') {
                $this->skipAttribute();
                return;
            }
            while ($this->pos < $this->len && $s[$this->pos] !== "\n") {
                if ($s[$this->pos] === '?' && ($s[$this->pos + 1] ?? '') === '>') {
                    return; // the closing tag ends a single-line comment
                }
                $this->pos++;
            }
            return;
        }
        if ($c === '/' && ($s[$this->pos + 1] ?? '') === '*') {
            $end = strpos($s, '*/', $this->pos + 2);
            if ($end === false) {
                $this->error('Unterminated comment starting line ' . $this->line);
            }
            $this->line += substr_count($s, "\n", $this->pos, $end - $this->pos);
            $this->pos = $end + 2;
            return;
        }

        // closing tag
        if ($c === '?' && ($s[$this->pos + 1] ?? '') === '>') {
            $this->push('op', ';');
            $this->pos += 2;
            if (($s[$this->pos] ?? '') === "\n") {
                $this->pos++;
                $this->line++;
            } elseif (substr($s, $this->pos, 2) === "\r\n") {
                $this->pos += 2;
                $this->line++;
            }
            $this->lexHtml();
            return;
        }

        // variable
        if ($c === '$' && $this->isIdentStart($s[$this->pos + 1] ?? '')) {
            $this->pos++;
            $this->push('var', $this->readIdent());
            return;
        }

        // the binary string prefix b"..." / b'...' / b<<<X: a no-op
        if (($c === 'b' || $c === 'B') && (($n = $s[$this->pos + 1] ?? '') === '"' || $n === "'" || substr($s, $this->pos + 1, 3) === '<<<')) {
            $this->pos++;
            $c = $n === '<' ? '<' : $n;
        } elseif ($this->isIdentStart($c) || ($c === '\\' && $this->isIdentStart($s[$this->pos + 1] ?? ''))) {
            // identifier / keyword (with namespace prefixes)
            $name = '';
            if ($c === '\\') { // fully-qualified name (\Foo\Bar) — the leading \ is kept
                $this->pos++;
                $name = '\\';
            }
            $name .= $this->readIdent();
            while (($s[$this->pos] ?? '') === '\\' && $this->isIdentStart($s[$this->pos + 1] ?? '')) {
                $this->pos++;
                $name .= '\\' . $this->readIdent();
            }
            $this->push('ident', $name);
            if (strcasecmp($name, '__halt_compiler') === 0 && preg_match('/\G\s*\(\s*\)\s*(;|\?>\r?\n?)/', $s, $m, 0, $this->pos)) {
                // __halt_compiler(); the rest of the file is data: __COMPILER_HALT_OFFSET__ is where it starts
                $this->push('op', '(');
                $this->push('op', ')');
                $this->push('op', ';');
                $this->haltOffset = $this->pos + strlen($m[0]);
                $this->pos = $this->len;
            }
            return;
        }

        // numbers
        if (ctype_digit($c) || ($c === '.' && ctype_digit($s[$this->pos + 1] ?? ''))) {
            $this->lexNumber();
            return;
        }

        if ($c === "'") {
            $this->lexSingleQuoted();
            return;
        }
        if ($c === '"') {
            $this->lexDoubleQuoted();
            return;
        }
        if ($c === '<' && substr($s, $this->pos, 3) === '<<<') {
            $this->lexHeredoc();
            return;
        }
        if ($c === '`') {
            $this->error('Backtick (shell) operator is not supported');
        }

        // operators
        foreach ([self::OPS3, self::OPS2] as $ops) {
            $n = strlen($ops[0]);
            $chunk = substr($s, $this->pos, $n);
            if (in_array($chunk, $ops, true)) {
                $this->push('op', $chunk);
                $this->pos += $n;
                return;
            }
        }
        if (str_contains(self::OPS1, $c)) {
            $this->push('op', $c);
            $this->pos++;
            return;
        }
        if ($c === '\\') { // grouped use: use A\{B, C};
            $this->push('op', '\\');
            $this->pos++;
            return;
        }
        if ($c === '$') {
            $this->push('op', '$');
            $this->pos++;
            return;
        }
        $this->error(sprintf('Unexpected character "%s"', ctype_print($c) ? $c : '\\x' . bin2hex($c)));
    }

    /** #[...]: skipped, its text is kept for the next token (Token::$attrs); strings inside may contain brackets */
    private function skipAttribute(): void
    {
        $depth = 0;
        $start = $this->pos + 2;
        $startLine = $this->line;
        while ($this->pos < $this->len) {
            $ch = $this->src[$this->pos++];
            if ($ch === '[') {
                $depth++;
            } elseif ($ch === ']') {
                if (--$depth === 0) {
                    $this->pendingAttrs[] = substr($this->src, $start, $this->pos - 1 - $start);
                    $this->pendingAttrLines[] = $startLine;
                    return;
                }
            } elseif ($ch === "\n") {
                $this->line++;
            } elseif ($ch === "'" || $ch === '"') {
                while ($this->pos < $this->len && $this->src[$this->pos] !== $ch) {
                    if ($this->src[$this->pos] === '\\') {
                        $this->pos++;
                    } elseif ($this->src[$this->pos] === "\n") {
                        $this->line++;
                    }
                    $this->pos++;
                }
                $this->pos++;
            }
        }
    }

    private function isIdentStart(string $c): bool
    {
        return $c !== '' && (ctype_alpha($c) || $c === '_' || ord($c) >= 0x80);
    }

    private function readIdent(): string
    {
        $start = $this->pos;
        while ($this->pos < $this->len) {
            $c = $this->src[$this->pos];
            if (ctype_alnum($c) || $c === '_' || ord($c) >= 0x80) {
                $this->pos++;
            } else {
                break;
            }
        }
        return substr($this->src, $start, $this->pos - $start);
    }

    private function lexNumber(): void
    {
        $s = $this->src;
        if (preg_match('/\G0[xX][0-9a-fA-F_]+/', $s, $m, 0, $this->pos)) {
            $this->pos += strlen($m[0]);
            $v = hexdec(str_replace('_', '', substr($m[0], 2)));
            $this->push(is_int($v) ? 'int' : 'float', $v);
            return;
        }
        if (preg_match('/\G0[bB][01_]+/', $s, $m, 0, $this->pos)) {
            $this->pos += strlen($m[0]);
            $v = bindec(str_replace('_', '', substr($m[0], 2)));
            $this->push(is_int($v) ? 'int' : 'float', $v);
            return;
        }
        if (preg_match('/\G0[oO]?[0-7_]+(?![0-9.eE])/', $s, $m, 0, $this->pos)) {
            $this->pos += strlen($m[0]);
            $digits = ltrim(str_replace('_', '', $m[0]), '0oO');
            $v = octdec($digits === '' ? '0' : $digits);
            $this->push(is_int($v) ? 'int' : 'float', $v);
            return;
        }
        if (!preg_match('/\G(?:[0-9][0-9_]*)?(?:\.[0-9][0-9_]*|\.(?![0-9.]))?(?:[eE][+-]?[0-9][0-9_]*)?/', $s, $m, 0, $this->pos)
            || $m[0] === '') {
            $this->error('Invalid numeric literal');
        }
        $this->pos += strlen($m[0]);
        $txt = str_replace('_', '', $m[0]);
        if (preg_match('/^0[0-9]+$/', $txt)) {
            $this->error('Invalid numeric literal'); // an octal literal with an 8 or 9 (019)
        }
        $num = $txt + 0; // PHP itself returns int or float (on overflow)
        if (preg_match('/[.eE]/', $txt)) {
            $num = (float)$txt;
        }
        $this->push(is_int($num) ? 'int' : 'float', $num);
    }

    private function lexSingleQuoted(): void
    {
        $line = $this->line;
        $this->pos++;
        $out = '';
        while (true) {
            if ($this->pos >= $this->len) {
                $this->error('Unterminated string');
            }
            $c = $this->src[$this->pos];
            if ($c === '\\' && in_array($this->src[$this->pos + 1] ?? '', ["'", '\\'], true)) {
                $out .= $this->src[$this->pos + 1];
                $this->pos += 2;
                continue;
            }
            if ($c === "'") {
                $this->pos++;
                break;
            }
            if ($c === "\n") {
                $this->line++;
            }
            $out .= $c;
            $this->pos++;
        }
        $this->push('string', $out, $line);
    }

    /** Finds the end of "..."; also accounts for double quotes inside {$...} */
    private function lexDoubleQuoted(): void
    {
        $line = $this->line;
        $s = $this->src;
        $i = $this->pos + 1;
        while (true) {
            if ($i >= $this->len) {
                $this->error('Unterminated string');
            }
            $c = $s[$i];
            if ($c === '\\') {
                $i += 2;
                continue;
            }
            if ($c === '"') {
                break;
            }
            if ($c === '{' && ($s[$i + 1] ?? '') === '$') {
                $i = $this->skipBraced($i);
                continue;
            }
            $i++;
        }
        $raw = substr($s, $this->pos + 1, $i - $this->pos - 1);
        $this->line += substr_count($raw, "\n");
        $this->pos = $i + 1;
        $this->pushInterpolated($raw, $line, false);
    }

    /** Skips a {$ ... } block, $i is at '{'; returns the position after '}' */
    private function skipBraced(int $i): int
    {
        $s = $this->src;
        $depth = 0;
        while ($i < $this->len) {
            $c = $s[$i];
            if ($c === '{') {
                $depth++;
            } elseif ($c === '}') {
                if (--$depth === 0) {
                    return $i + 1;
                }
            } elseif ($c === "'" || $c === '"') {
                $i++;
                while ($i < $this->len && $s[$i] !== $c) {
                    if ($s[$i] === '\\') {
                        $i++;
                    }
                    $i++;
                }
            }
            $i++;
        }
        $this->error('Unterminated {$ expression in string');
    }

    private function lexHeredoc(): void
    {
        $line = $this->line;
        if (!preg_match('/\G<<<[ \t]*(["\']?)([A-Za-z_][A-Za-z0-9_]*)\1(\r\n|\n|\r)/', $this->src, $m, 0, $this->pos)) {
            $this->error('Invalid heredoc start');
        }
        $nowdoc = $m[1] === "'";
        $label = $m[2];
        $bodyStart = $this->pos + strlen($m[0]);
        if (!preg_match('/(?<=[\r\n])([ \t]*)' . $label . '\b/', $this->src, $em, PREG_OFFSET_CAPTURE, $bodyStart)) {
            $this->line += substr_count($this->src, "\n", $this->pos, $this->len - $this->pos);
            $this->pos = $this->len;
            $this->error(trim(substr($this->src, $bodyStart)) === '' && !str_contains(substr($this->src, $bodyStart), "\n")
                ? 'syntax error, unexpected end of file'
                : 'syntax error, unexpected end of file, expecting variable or heredoc end or "${" or "{$"');
        }
        $closeLineStart = $em[0][1];
        $indent = $em[1][0];
        $body = substr($this->src, $bodyStart, max(0, $closeLineStart - $bodyStart));
        $body = preg_replace('/(\r\n|\n|\r)\z/', '', $body);
        if ($indent !== '') {
            $this->line++;
            if (str_contains($indent, ' ') && str_contains($indent, "\t")) {
                $this->line += substr_count($body, "\n");
                $this->error('Invalid indentation - tabs and spaces cannot be mixed');
            }
            $want = strlen($indent);
            $bad = $indent[0] === ' ' ? "\t" : ' ';
            $lines = preg_split('/(\r\n|\n|\r)/', $body, -1, PREG_SPLIT_DELIM_CAPTURE);
            for ($i = 0; $i < count($lines); $i += 2) {
                $l = $lines[$i];
                $n = 0;
                while ($n < $want && $n < strlen($l) && ($l[$n] === ' ' || $l[$n] === "\t")) {
                    if ($l[$n] === $bad) {
                        $this->error('Invalid indentation - tabs and spaces cannot be mixed');
                    }
                    $n++;
                }
                if ($n < $want && $n < strlen($l)) {
                    $this->error('Invalid body indentation level (expecting an indentation level of at least ' . $want . ')');
                }
                $lines[$i] = substr($l, $n);
                $this->line++;
            }
            $this->line = $line;
            $body = implode('', $lines);
        }
        $this->line += substr_count($this->src, "\n", $this->pos, $closeLineStart - $this->pos);
        $this->pos = $closeLineStart + strlen($em[0][0]);
        if ($nowdoc) {
            $this->push('string', $body, $line);
        } else {
            $this->pushInterpolated($body, $line, true);
        }
    }

    /** UTF-8 bytes of a code point, without rejecting surrogates */
    private static function utf8(int $cp): string
    {
        return match (true) {
            $cp < 0x80 => chr($cp),
            $cp < 0x800 => chr(0xC0 | $cp >> 6) . chr(0x80 | $cp & 0x3F),
            $cp < 0x10000 => chr(0xE0 | $cp >> 12) . chr(0x80 | $cp >> 6 & 0x3F) . chr(0x80 | $cp & 0x3F),
            default => chr(0xF0 | $cp >> 18) . chr(0x80 | $cp >> 12 & 0x3F) . chr(0x80 | $cp >> 6 & 0x3F) . chr(0x80 | $cp & 0x3F),
        };
    }

    /**
     * Splits a double-quoted string into parts: ['s', text] or ['e', php-code, line].
     */
    private function pushInterpolated(string $raw, int $line, bool $heredoc): void
    {
        $parts = [];
        $buf = '';
        $n = strlen($raw);
        $i = 0;
        $curLine = $heredoc ? $line + 1 : $line; // a heredoc body starts on the line after <<<
        while ($i < $n) {
            $c = $raw[$i];
            if ($c === '\\' && $i + 1 < $n) {
                $d = $raw[$i + 1];
                switch ($d) {
                    case 'n': $buf .= "\n"; $i += 2; continue 2;
                    case 't': $buf .= "\t"; $i += 2; continue 2;
                    case 'r': $buf .= "\r"; $i += 2; continue 2;
                    case 'v': $buf .= "\v"; $i += 2; continue 2;
                    case 'e': $buf .= "\e"; $i += 2; continue 2;
                    case 'f': $buf .= "\f"; $i += 2; continue 2;
                    case '\\': $buf .= '\\'; $i += 2; continue 2;
                    case '$': $buf .= '$'; $i += 2; continue 2;
                    case '"':
                        $buf .= $heredoc ? '\\"' : '"';
                        $i += 2;
                        continue 2;
                    case 'u':
                        if (($raw[$i + 2] ?? '') !== '{') {
                            break; // "\u" without "{" stays as it is
                        }
                        if (!preg_match('/\G\\\\u\{([0-9a-fA-F]+)\}/', $raw, $m, 0, $i)) {
                            $this->error('Invalid UTF-8 codepoint escape sequence');
                        }
                        $cp = hexdec($m[1]);
                        if ($cp > 0x10FFFF) {
                            $this->error('Invalid UTF-8 codepoint escape sequence: Codepoint too large');
                        }
                        $buf .= self::utf8((int)$cp); // surrogates too (CESU-8), as PHP does
                        $i += strlen($m[0]);
                        continue 2;
                    case 'x':
                        if (preg_match('/\G\\\\x([0-9a-fA-F]{1,2})/', $raw, $m, 0, $i)) {
                            $buf .= chr((int)hexdec($m[1]));
                            $i += strlen($m[0]);
                            continue 2;
                        }
                        break;
                    default:
                        if ($d >= '0' && $d <= '7' && preg_match('/\G\\\\([0-7]{1,3})/', $raw, $m, 0, $i)) {
                            $buf .= chr(octdec($m[1]) & 0xFF);
                            $i += strlen($m[0]);
                            continue 2;
                        }
                }
                $buf .= '\\';
                $i++;
                continue;
            }
            if ($c === '$' && $i + 1 < $n && $this->isIdentStart($raw[$i + 1])) {
                $j = $i + 1;
                while ($j < $n && (ctype_alnum($raw[$j]) || $raw[$j] === '_' || ord($raw[$j]) >= 0x80)) {
                    $j++;
                }
                $code = substr($raw, $i, $j - $i);
                // "$a[0]", "$a[key]", "$a[$k]" forms
                if ($j < $n && $raw[$j] === '[' && preg_match('/\G\[(-?[0-9]+|[A-Za-z_][A-Za-z0-9_]*|\$[A-Za-z_][A-Za-z0-9_]*)\]/', $raw, $m, 0, $j)) {
                    $k = $m[1];
                    if ($k[0] !== '$' && !preg_match('/^-?[0-9]+$/', $k)) {
                        $k = var_export($k, true);
                    }
                    $code .= '[' . $k . ']';
                    $j += strlen($m[0]);
                } elseif ($j < $n && $raw[$j] === '[' && preg_match('/\G\[(?:[\'" \t\r\n]|$)/', $raw, $m, 0, $j)) {
                    $this->line = $curLine;
                    $this->error('syntax error, unexpected string content "", expecting "-" or identifier or variable or number');
                }
                // "$obj->prop" and "$obj?->prop" forms (one level)
                elseif ($j < $n && preg_match('/\G(\??->)([A-Za-z_\x80-\xff][A-Za-z0-9_\x80-\xff]*)/', $raw, $m, 0, $j)) {
                    $code .= $m[1] . $m[2];
                    $j += strlen($m[0]);
                }
                if ($buf !== '') {
                    $parts[] = ['s', $buf];
                    $buf = '';
                }
                $parts[] = ['e', $code, $curLine];
                $i = $j;
                continue;
            }
            if ($c === '$' && ($raw[$i + 1] ?? '') === '{') {
                // "${name}", "${name[...]}" and "${expr}" (deprecated since PHP 8.2)
                $depth = 0;
                $j = $i + 1;
                while ($j < $n) {
                    $ch = $raw[$j];
                    if ($ch === '{') {
                        $depth++;
                    } elseif ($ch === '}' && --$depth === 0) {
                        break;
                    }
                    $j++;
                }
                $inner = substr($raw, $i + 2, $j - $i - 2);
                if (preg_match('/^[A-Za-z_\x80-\xff][A-Za-z0-9_\x80-\xff]*(\[|$)/', $inner)) {
                    $code = '$' . $inner;
                    self::$deprecations[] = [$this->file, $curLine, 'Using ${var} in strings is deprecated, use {$var} instead'];
                } else {
                    $code = '${' . $inner . '}';
                    self::$deprecations[] = [$this->file, $curLine,
                        'Using ${expr} (variable variables) in strings is deprecated, use {${expr}} instead'];
                }
                if ($buf !== '') {
                    $parts[] = ['s', $buf];
                    $buf = '';
                }
                $parts[] = ['e', $code, $curLine];
                $i = $j + 1;
                continue;
            }
            if ($c === '{' && ($raw[$i + 1] ?? '') === '$') {
                $depth = 0;
                $j = $i;
                while ($j < $n) {
                    $ch = $raw[$j];
                    if ($ch === '{') {
                        $depth++;
                    } elseif ($ch === '}') {
                        if (--$depth === 0) {
                            break;
                        }
                    } elseif ($ch === "'" || $ch === '"') {
                        $j++;
                        while ($j < $n && $raw[$j] !== $ch) {
                            if ($raw[$j] === '\\') {
                                $j++;
                            }
                            $j++;
                        }
                    }
                    $j++;
                }
                if ($buf !== '') {
                    $parts[] = ['s', $buf];
                    $buf = '';
                }
                $parts[] = ['e', substr($raw, $i + 1, $j - $i - 1), $curLine];
                $i = $j + 1;
                continue;
            }
            if ($c === "\n") {
                $curLine++;
            }
            $buf .= $c;
            $i++;
        }
        if ($buf !== '' || $parts === []) {
            $parts[] = ['s', $buf];
        }
        if (count($parts) === 1 && $parts[0][0] === 's') {
            $this->push('string', $parts[0][1], $line);
        } else {
            $this->push('interp', $parts, $line);
        }
    }
}
