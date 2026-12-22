<?php
// token_get_all() and token_name() (module 'tokenizer' in src/Driver.php): PHP 8.6's tokens, ids and texts, for
// code that splits PHP source (Blade's compiler, code generators). The tables are PHP 8.6's (generated with its
// tokenizer extension).

final class __PhpnTokenizer
{
    public const NAMES = [260 => 'T_LNUMBER', 261 => 'T_DNUMBER', 262 => 'T_STRING', 263 => 'T_NAME_FULLY_QUALIFIED',
        264 => 'T_NAME_RELATIVE', 265 => 'T_NAME_QUALIFIED', 266 => 'T_VARIABLE', 267 => 'T_INLINE_HTML',
        268 => 'T_ENCAPSED_AND_WHITESPACE', 269 => 'T_CONSTANT_ENCAPSED_STRING', 270 => 'T_STRING_VARNAME',
        271 => 'T_NUM_STRING', 272 => 'T_INCLUDE', 273 => 'T_INCLUDE_ONCE', 274 => 'T_EVAL', 275 => 'T_REQUIRE',
        276 => 'T_REQUIRE_ONCE', 277 => 'T_LOGICAL_OR', 278 => 'T_LOGICAL_XOR', 279 => 'T_LOGICAL_AND',
        280 => 'T_PRINT', 281 => 'T_YIELD', 282 => 'T_YIELD_FROM', 283 => 'T_INSTANCEOF', 284 => 'T_NEW',
        285 => 'T_CLONE', 286 => 'T_EXIT', 287 => 'T_IF', 288 => 'T_ELSEIF', 289 => 'T_ELSE', 290 => 'T_ENDIF',
        291 => 'T_ECHO', 292 => 'T_DO', 293 => 'T_WHILE', 294 => 'T_ENDWHILE', 295 => 'T_FOR', 296 => 'T_ENDFOR',
        297 => 'T_FOREACH', 298 => 'T_ENDFOREACH', 299 => 'T_DECLARE', 300 => 'T_ENDDECLARE', 301 => 'T_AS',
        302 => 'T_SWITCH', 303 => 'T_ENDSWITCH', 304 => 'T_CASE', 305 => 'T_DEFAULT', 306 => 'T_MATCH',
        307 => 'T_BREAK', 308 => 'T_CONTINUE', 309 => 'T_GOTO', 310 => 'T_FUNCTION', 311 => 'T_FN', 312 => 'T_CONST',
        313 => 'T_RETURN', 314 => 'T_TRY', 315 => 'T_CATCH', 316 => 'T_FINALLY', 317 => 'T_THROW', 318 => 'T_USE',
        319 => 'T_INSTEADOF', 320 => 'T_GLOBAL', 321 => 'T_STATIC', 322 => 'T_ABSTRACT', 323 => 'T_FINAL',
        324 => 'T_PRIVATE', 325 => 'T_PROTECTED', 326 => 'T_PUBLIC', 327 => 'T_PRIVATE_SET', 328 => 'T_PROTECTED_SET',
        329 => 'T_PUBLIC_SET', 330 => 'T_READONLY', 331 => 'T_VAR', 332 => 'T_UNSET', 333 => 'T_ISSET',
        334 => 'T_EMPTY', 335 => 'T_HALT_COMPILER', 336 => 'T_CLASS', 337 => 'T_TRAIT', 338 => 'T_INTERFACE',
        339 => 'T_ENUM', 340 => 'T_EXTENDS', 341 => 'T_IMPLEMENTS', 342 => 'T_NAMESPACE', 343 => 'T_LIST',
        344 => 'T_ARRAY', 345 => 'T_CALLABLE', 346 => 'T_LINE', 347 => 'T_FILE', 348 => 'T_DIR', 349 => 'T_CLASS_C',
        350 => 'T_TRAIT_C', 351 => 'T_METHOD_C', 352 => 'T_FUNC_C', 353 => 'T_PROPERTY_C', 354 => 'T_NS_C',
        355 => 'T_ATTRIBUTE', 356 => 'T_PLUS_EQUAL', 357 => 'T_MINUS_EQUAL', 358 => 'T_MUL_EQUAL',
        359 => 'T_DIV_EQUAL', 360 => 'T_CONCAT_EQUAL', 361 => 'T_MOD_EQUAL', 362 => 'T_AND_EQUAL', 363 => 'T_OR_EQUAL',
        364 => 'T_XOR_EQUAL', 365 => 'T_SL_EQUAL', 366 => 'T_SR_EQUAL', 367 => 'T_COALESCE_EQUAL',
        368 => 'T_BOOLEAN_OR', 369 => 'T_BOOLEAN_AND', 370 => 'T_IS_EQUAL', 371 => 'T_IS_NOT_EQUAL',
        372 => 'T_IS_IDENTICAL', 373 => 'T_IS_NOT_IDENTICAL', 374 => 'T_IS_SMALLER_OR_EQUAL',
        375 => 'T_IS_GREATER_OR_EQUAL', 376 => 'T_SPACESHIP', 377 => 'T_SL', 378 => 'T_SR', 379 => 'T_INC',
        380 => 'T_DEC', 381 => 'T_INT_CAST', 382 => 'T_DOUBLE_CAST', 383 => 'T_STRING_CAST', 384 => 'T_ARRAY_CAST',
        385 => 'T_OBJECT_CAST', 386 => 'T_BOOL_CAST', 387 => 'T_UNSET_CAST', 388 => 'T_VOID_CAST',
        389 => 'T_OBJECT_OPERATOR', 390 => 'T_NULLSAFE_OBJECT_OPERATOR', 391 => 'T_DOUBLE_ARROW', 392 => 'T_COMMENT',
        393 => 'T_DOC_COMMENT', 394 => 'T_OPEN_TAG', 395 => 'T_OPEN_TAG_WITH_ECHO', 396 => 'T_CLOSE_TAG',
        397 => 'T_WHITESPACE', 398 => 'T_START_HEREDOC', 399 => 'T_END_HEREDOC', 400 => 'T_DOLLAR_OPEN_CURLY_BRACES',
        401 => 'T_CURLY_OPEN', 402 => 'T_DOUBLE_COLON', 403 => 'T_NS_SEPARATOR', 404 => 'T_ELLIPSIS',
        405 => 'T_COALESCE', 406 => 'T_POW', 407 => 'T_POW_EQUAL', 408 => 'T_PIPE',
        409 => 'T_AMPERSAND_FOLLOWED_BY_VAR_OR_VARARG', 410 => 'T_AMPERSAND_NOT_FOLLOWED_BY_VAR_OR_VARARG',
        411 => 'T_BAD_CHARACTER'];
    public const KEYWORDS = ['abstract' => 322, 'and' => 279, 'array' => 344, 'as' => 301, 'break' => 307,
        'callable' => 345, 'case' => 304, 'catch' => 315, 'class' => 336, 'clone' => 285, 'const' => 312,
        'continue' => 308, 'declare' => 299, 'default' => 305, 'do' => 292, 'echo' => 291, 'else' => 289,
        'elseif' => 288, 'empty' => 334, 'enddeclare' => 300, 'endfor' => 296, 'endforeach' => 298, 'endif' => 290,
        'endswitch' => 303, 'endwhile' => 294, 'eval' => 274, 'exit' => 286, 'die' => 286, 'extends' => 340,
        'final' => 323, 'finally' => 316, 'fn' => 311, 'for' => 295, 'foreach' => 297, 'function' => 310,
        'global' => 320, 'goto' => 309, 'if' => 287, 'implements' => 341, 'include' => 272, 'include_once' => 273,
        'instanceof' => 283, 'insteadof' => 319, 'interface' => 338, 'isset' => 333, 'list' => 343, 'match' => 306,
        'namespace' => 342, 'new' => 284, 'or' => 277, 'print' => 280, 'private' => 324, 'protected' => 325,
        'public' => 326, 'readonly' => 330, 'require' => 275, 'require_once' => 276, 'return' => 313, 'static' => 321,
        'switch' => 302, 'throw' => 317, 'trait' => 337, 'try' => 314, 'unset' => 332, 'use' => 318, 'var' => 331,
        'while' => 293, 'xor' => 278, 'yield' => 281, '__class__' => 349, '__dir__' => 348, '__file__' => 347,
        '__function__' => 352, '__line__' => 346, '__method__' => 351, '__namespace__' => 354, '__trait__' => 350,
        '__property__' => 353, '__halt_compiler' => 335];
    public const OPS = ['+=' => 356, '-=' => 357, '*=' => 358, '/=' => 359, '.=' => 360, '%=' => 361, '&=' => 362,
        '|=' => 363, '^=' => 364, '<<=' => 365, '>>=' => 366, '??=' => 367, '||' => 368, '&&' => 369, '==' => 370,
        '!=' => 371, '<>' => 371, '===' => 372, '!==' => 373, '<=' => 374, '>=' => 375, '<=>' => 376, '<<' => 377,
        '>>' => 378, '++' => 379, '--' => 380, '->' => 389, '?->' => 390, '=>' => 391, '::' => 402, '\\' => 403,
        '...' => 404, '??' => 405, '**' => 406, '**=' => 407, '#[' => 355, '|>' => 408];
    public const CASTS = ['int' => 381, 'integer' => 381, 'float' => 382, 'double' => 382, 'real' => 382,
        'string' => 383, 'binary' => 383, 'array' => 384, 'object' => 385, 'bool' => 386, 'boolean' => 386,
        'unset' => 387, 'void' => 388];
    private string $s;
    private int $n;
    private int $i = 0;
    private int $line = 1;
    /** @var array<int, array{0: int, 1: string, 2: int}|string> */
    private array $out = [];

    public function __construct(string $s)
    {
        $this->s = $s;
        $this->n = strlen($s);
    }

    private function emit(int|string $id, string $text): void
    {
        if (is_int($id)) {
            $this->out[] = [$id, $text, $this->line];
        } else {
            $this->out[] = $text;
        }
        $this->line += substr_count($text, "\n");
    }

    /** @return array<int, array{0: int, 1: string, 2: int}|string> */
    public function run(): array
    {
        while ($this->i < $this->n) {
            $this->html();
            $this->php(false);
        }
        return $this->out;
    }

    /** inline HTML up to an open tag, then the tag */
    private function html(): void
    {
        $s = $this->s;
        $start = $this->i;
        $p = $start;
        while (($p = strpos($s, '<?', $p)) !== false) {
            if (substr($s, $p + 2, 1) === '=') {
                break;
            }
            if (strtolower(substr($s, $p + 2, 3)) === 'php' && ($p + 5 >= $this->n || ctype_space($s[$p + 5]))) {
                break;
            }
            $p += 2;
        }
        $end = $p === false ? $this->n : $p;
        if ($end > $start) {
            $this->emit(T_INLINE_HTML, substr($s, $start, $end - $start));
        }
        $this->i = $end;
        if ($p === false) {
            return;
        }
        if ($s[$p + 2] === '=') {
            $this->emit(T_OPEN_TAG_WITH_ECHO, '<?=');
            $this->i = $p + 3;
            return;
        }
        $len = 5;
        if ($p + 5 < $this->n) {
            $len += $s[$p + 5] === "\r" && ($s[$p + 6] ?? '') === "\n" ? 2 : 1;
        }
        $this->emit(T_OPEN_TAG, substr($s, $p, $len));
        $this->i = $p + $len;
    }

    /** the last significant token (not whitespace or a comment) */
    private function prevSignificant(): int|string|null
    {
        for ($k = count($this->out) - 1; $k >= 0; $k--) {
            $t = $this->out[$k];
            if (is_array($t) && in_array($t[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }
            return is_array($t) ? $t[0] : $t;
        }
        return null;
    }

    /**
     * PHP code up to a close tag (or, with $brace, the `}` that ends a {$...} in a string; returns true when found).
     */
    private function php(bool $brace): bool
    {
        $s = $this->s;
        $depth = 0;
        while ($this->i < $this->n) {
            $c = $s[$this->i];
            $rest = $this->n - $this->i;
            // whitespace
            if (ctype_space($c)) {
                $len = strspn($s, " \t\n\r\v\f", $this->i);
                $this->emit(T_WHITESPACE, substr($s, $this->i, $len));
                $this->i += $len;
                continue;
            }
            // close tag
            if ($c === '?' && ($s[$this->i + 1] ?? '') === '>' && !$brace) {
                $len = 2;
                if (($s[$this->i + 2] ?? '') === "\n") {
                    $len = 3;
                } elseif (($s[$this->i + 2] ?? '') === "\r") {
                    $len = ($s[$this->i + 3] ?? '') === "\n" ? 4 : 3;
                }
                $this->emit(T_CLOSE_TAG, substr($s, $this->i, $len));
                $this->i += $len;
                return false;
            }
            // comments
            if ($c === '#' && ($s[$this->i + 1] ?? '') === '[') {
                $this->emit(T_ATTRIBUTE, '#[');
                $this->i += 2;
                continue;
            }
            if ($c === '#' || ($c === '/' && ($s[$this->i + 1] ?? '') === '/')) {
                $end = $this->i;
                while ($end < $this->n && $s[$end] !== "\n" && $s[$end] !== "\r" && !($s[$end] === '?' && ($s[$end + 1] ?? '') === '>')) {
                    $end++;
                }
                $this->emit(T_COMMENT, substr($s, $this->i, $end - $this->i));
                $this->i = $end;
                continue;
            }
            if ($c === '/' && ($s[$this->i + 1] ?? '') === '*') {
                $end = strpos($s, '*/', $this->i + 2);
                $end = $end === false ? $this->n : $end + 2;
                $text = substr($s, $this->i, $end - $this->i);
                $doc = strlen($text) > 4 && $text[2] === '*' && ctype_space($text[3]);
                $this->emit($doc ? T_DOC_COMMENT : T_COMMENT, $text);
                $this->i = $end;
                continue;
            }
            // variables
            if ($c === '$' && $rest > 1 && self::nameStart($s[$this->i + 1])) {
                $len = 1 + self::nameLen($s, $this->i + 1);
                $this->emit(T_VARIABLE, substr($s, $this->i, $len));
                $this->i += $len;
                continue;
            }
            // numbers
            if (ctype_digit($c) || ($c === '.' && $rest > 1 && ctype_digit($s[$this->i + 1]))) {
                $this->number();
                continue;
            }
            // names and keywords
            if (self::nameStart($c) || ($c === '\\' && $rest > 1 && self::nameStart($s[$this->i + 1]))) {
                $this->name();
                continue;
            }
            // strings
            if ($c === "'") {
                $end = $this->i + 1;
                while ($end < $this->n && $s[$end] !== "'") {
                    $end += $s[$end] === '\\' ? 2 : 1;
                }
                $end = min($end + 1, $this->n);
                $this->emit(T_CONSTANT_ENCAPSED_STRING, substr($s, $this->i, $end - $this->i));
                $this->i = $end;
                continue;
            }
            if ($c === '"' || $c === '`') {
                $this->quoted($c);
                continue;
            }
            if ($c === '<' && substr($s, $this->i, 3) === '<<<' && preg_match('/\G<<<[ \t]*(["\']?)([A-Za-z_\x80-\xff][A-Za-z0-9_\x80-\xff]*)\1(\r\n|\n|\r)/', $s, $m, 0, $this->i)) {
                $this->heredoc($m);
                continue;
            }
            // casts
            if ($c === '(' && preg_match('/\G\([ \t]*([A-Za-z]+)[ \t]*\)/', $s, $m, 0, $this->i) && isset(self::CASTS[strtolower($m[1])])) {
                $this->emit(self::CASTS[strtolower($m[1])], $m[0]);
                $this->i += strlen($m[0]);
                continue;
            }
            // braces inside an interpolated {$...}
            if ($brace) {
                if ($c === '{') {
                    $depth++;
                } elseif ($c === '}') {
                    if ($depth === 0) {
                        $this->emit('}', '}');
                        $this->i++;
                        return true;
                    }
                    $depth--;
                }
            }
            // operators
            foreach ([3, 2] as $len) {
                $op = substr($s, $this->i, $len);
                if (strlen($op) === $len && isset(self::OPS[$op])) {
                    $this->emit(self::OPS[$op], $op);
                    $this->i += $len;
                    continue 2;
                }
            }
            if ($c === '\\') {
                $this->emit(T_NS_SEPARATOR, '\\');
                $this->i++;
                continue;
            }
            if ($c === '&') {
                $j = $this->i + 1;
                while ($j < $this->n && ctype_space($s[$j])) {
                    $j++;
                }
                $follow = ($s[$j] ?? '') === '$' || substr($s, $j, 3) === '...';
                $this->emit($follow ? T_AMPERSAND_FOLLOWED_BY_VAR_OR_VARARG : T_AMPERSAND_NOT_FOLLOWED_BY_VAR_OR_VARARG, '&');
                $this->i++;
                continue;
            }
            $this->emit($c, $c);
            $this->i++;
        }
        return false;
    }

    private static function nameStart(string $c): bool
    {
        return ctype_alpha($c) || $c === '_' || ord($c) >= 0x80;
    }

    private static function nameLen(string $s, int $at): int
    {
        $j = $at;
        $n = strlen($s);
        while ($j < $n && (ctype_alnum($s[$j]) || $s[$j] === '_' || ord($s[$j]) >= 0x80)) {
            $j++;
        }
        return $j - $at;
    }

    private function number(): void
    {
        $s = $this->s;
        if (preg_match('/\G0[xX][0-9a-fA-F]+(_[0-9a-fA-F]+)*/', $s, $m, 0, $this->i)
            || preg_match('/\G0[bB][01]+(_[01]+)*/', $s, $m, 0, $this->i)
            || preg_match('/\G0[oO][0-7]+(_[0-7]+)*/', $s, $m, 0, $this->i)) {
            $v = str_replace('_', '', $m[0]);
            $base = ['x' => 16, 'b' => 2, 'o' => 8][strtolower($v[1])];
            $digits = ltrim(substr($v, 2), '0');
            $max = ['16' => '7fffffffffffffff', '2' => str_repeat('1', 63), '8' => '777777777777777777777'][$base];
            $big = strlen($digits) > strlen($max) || (strlen($digits) === strlen($max) && strcasecmp($digits, $max) > 0);
            $this->emit($big ? T_DNUMBER : T_LNUMBER, $m[0]);
            $this->i += strlen($m[0]);
            return;
        }
        preg_match('/\G(([0-9]+(_[0-9]+)*)?\.[0-9]+(_[0-9]+)*|[0-9]+(_[0-9]+)*\.([0-9]+(_[0-9]+)*)?|[0-9]+(_[0-9]+)*)([eE][+-]?[0-9]+(_[0-9]+)*)?/',
            $s, $m, 0, $this->i);
        $text = $m[0];
        $int = !str_contains($text, '.') && !str_contains(strtolower($text), 'e');
        if ($int) {
            $v = str_replace('_', '', $text);
            if ($v[0] === '0' && strlen($v) > 1) {
                $big = strlen(ltrim($v, '0')) > 21 || (strlen(ltrim($v, '0')) === 21 && strcmp(ltrim($v, '0'), '777777777777777777777') > 0);
            } else {
                $big = strlen($v) > 19 || (strlen($v) === 19 && strcmp($v, '9223372036854775807') > 0);
            }
            $this->emit($big ? T_DNUMBER : T_LNUMBER, $text);
        } else {
            $this->emit(T_DNUMBER, $text);
        }
        $this->i += strlen($text);
    }

    private function name(): void
    {
        $s = $this->s;
        preg_match('/\G\\\\?[A-Za-z_\x80-\xff][A-Za-z0-9_\x80-\xff]*(\\\\[A-Za-z_\x80-\xff][A-Za-z0-9_\x80-\xff]*)*/', $s, $m, 0, $this->i);
        $text = $m[0];
        $this->i += strlen($text);
        $prev = $this->prevSignificant();
        $member = $prev === T_OBJECT_OPERATOR || $prev === T_NULLSAFE_OBJECT_OPERATOR;
        if ($text[0] === '\\') {
            $this->emit(T_NAME_FULLY_QUALIFIED, $text);
            return;
        }
        if (str_contains($text, '\\')) {
            $this->emit(strtolower(strstr($text, '\\', true)) === 'namespace' ? T_NAME_RELATIVE : T_NAME_QUALIFIED, $text);
            return;
        }
        $lc = strtolower($text);
        if ($lc === 'enum' && !$member && preg_match('/\G[ \t\r\n]+(?!(?i:extends|implements)\b)[A-Za-z_\x80-\xff]/', $s, $m2, 0, $this->i)) {
            $this->emit(T_ENUM, $text);
            return;
        }
        if ($member || !isset(self::KEYWORDS[$lc])) {
            $this->emit(T_STRING, $text);
            return;
        }
        // PHP 8.4 asymmetric visibility: public(set), protected(set), private(set)
        if (($lc === 'public' || $lc === 'protected' || $lc === 'private')
            && preg_match('/\G[ \t]*\([ \t]*set[ \t]*\)/i', $s, $m2, 0, $this->i)) {
            $this->emit(['public' => T_PUBLIC_SET, 'protected' => T_PROTECTED_SET, 'private' => T_PRIVATE_SET][$lc], $text . $m2[0]);
            $this->i += strlen($m2[0]);
            return;
        }
        if ($lc === 'yield' && preg_match('/\G([ \t\r\n]+)from\b/i', $s, $m2, 0, $this->i)) {
            $this->emit(T_YIELD_FROM, $text . $m2[0]);
            $this->i += strlen($m2[0]);
            return;
        }
        $this->emit(self::KEYWORDS[$lc], $text);
    }

    /** a "..." or `...` string: one T_CONSTANT_ENCAPSED_STRING, or its parts when it interpolates */
    private function quoted(string $q): void
    {
        $s = $this->s;
        $j = $this->i + 1;
        $interp = false;
        while ($j < $this->n && $s[$j] !== $q) {
            if ($s[$j] === '\\') {
                $j += 2;
                continue;
            }
            if (($s[$j] === '$' && ($j + 1 < $this->n) && (self::nameStart($s[$j + 1]) || $s[$j + 1] === '{'))
                || ($s[$j] === '{' && ($s[$j + 1] ?? '') === '$')) {
                $interp = true;
                break;
            }
            $j++;
        }
        if (!$interp && $j >= $this->n) {
            // unterminated: the quote, then the rest of the file
            $this->emit($q, $q);
            if ($this->n > $this->i + 1) {
                $this->emit(T_ENCAPSED_AND_WHITESPACE, substr($s, $this->i + 1));
            }
            $this->i = $this->n;
            return;
        }
        if (!$interp && $q === '"') {
            $end = min($j + 1, $this->n);
            $this->emit(T_CONSTANT_ENCAPSED_STRING, substr($s, $this->i, $end - $this->i));
            $this->i = $end;
            return;
        }
        $this->emit($q, $q);
        $this->i++;
        $this->parts(fn (int $at) => $s[$at] === $q);
        if ($this->i < $this->n) {
            $this->emit($q, $q);
            $this->i++;
        }
    }

    /** heredoc / nowdoc */
    private function heredoc(array $m): void
    {
        $s = $this->s;
        $this->emit(T_START_HEREDOC, $m[0]);
        $this->i += strlen($m[0]);
        $label = $m[2];
        $now = $m[1] === "'";
        // the closing label: at the start of a line (after indentation), not followed by a name character
        $re = '/(?:^|(?<=\n)|(?<=\r))[ \t]*' . preg_quote($label, '/') . '(?![A-Za-z0-9_\x80-\xff])/';
        $endAt = preg_match($re, $s, $mm, PREG_OFFSET_CAPTURE, $this->i) ? $mm[0][1] : $this->n;
        if ($now || $endAt === $this->i) {
            if ($endAt > $this->i) {
                $this->emit(T_ENCAPSED_AND_WHITESPACE, substr($s, $this->i, $endAt - $this->i));
            }
            $this->i = $endAt;
        } else {
            $this->parts(fn (int $at) => $at >= $endAt);
            $this->i = max($this->i, $endAt);
        }
        if ($endAt < $this->n) {
            $this->emit(T_END_HEREDOC, $mm[0][0]);
            $this->i = $endAt + strlen($mm[0][0]);
        }
    }

    /** the parts of an interpolated string, up to where $stop says it ends */
    private function parts(callable $stop): void
    {
        $s = $this->s;
        $lit = '';
        $flush = function () use (&$lit): void {
            if ($lit !== '') {
                $this->emit(T_ENCAPSED_AND_WHITESPACE, $lit);
                $lit = '';
            }
        };
        while ($this->i < $this->n && !$stop($this->i)) {
            $c = $s[$this->i];
            if ($c === '\\' && $this->i + 1 < $this->n) {
                $lit .= $c . $s[$this->i + 1];
                $this->i += 2;
                continue;
            }
            if ($c === '{' && ($s[$this->i + 1] ?? '') === '$') {
                $flush();
                $this->emit(T_CURLY_OPEN, '{');
                $this->i++;
                $this->php(true);
                continue;
            }
            if ($c === '$' && ($s[$this->i + 1] ?? '') === '{') {
                $flush();
                $this->emit(T_DOLLAR_OPEN_CURLY_BRACES, '${');
                $this->i += 2;
                if (preg_match('/\G[A-Za-z_\x80-\xff][A-Za-z0-9_\x80-\xff]*(?=[\[}])/', $s, $m, 0, $this->i)) {
                    $this->emit(T_STRING_VARNAME, $m[0]);
                    $this->i += strlen($m[0]);
                }
                $this->php(true);
                continue;
            }
            if ($c === '$' && $this->i + 1 < $this->n && self::nameStart($s[$this->i + 1])) {
                $flush();
                $len = 1 + self::nameLen($s, $this->i + 1);
                $this->emit(T_VARIABLE, substr($s, $this->i, $len));
                $this->i += $len;
                if (($s[$this->i] ?? '') === '[' && preg_match('/\G\[(-?[0-9]+|[A-Za-z_\x80-\xff][A-Za-z0-9_\x80-\xff]*|\$[A-Za-z_\x80-\xff][A-Za-z0-9_\x80-\xff]*)\]/', $s, $m, 0, $this->i)) {
                    $this->emit('[', '[');
                    $k = $m[1];
                    $id = $k[0] === '$' ? T_VARIABLE : (preg_match('/^-?[0-9]+$/', $k) ? T_NUM_STRING : T_STRING);
                    if ($k[0] === '-') {
                        $this->emit('-', '-');
                        $k = substr($k, 1);
                    }
                    $this->emit($id, $k);
                    $this->emit(']', ']');
                    $this->i += strlen($m[0]);
                } elseif (preg_match('/\G(\?->|->)([A-Za-z_\x80-\xff][A-Za-z0-9_\x80-\xff]*)/', $s, $m, 0, $this->i)) {
                    $this->emit($m[1] === '->' ? T_OBJECT_OPERATOR : T_NULLSAFE_OBJECT_OPERATOR, $m[1]);
                    $this->emit(T_STRING, $m[2]);
                    $this->i += strlen($m[0]);
                }
                continue;
            }
            $lit .= $c;
            $this->i++;
        }
        $flush();
    }
}

/** token_get_all(): the tokens of PHP source, as PHP 8.3 returns them ($flags: TOKEN_PARSE is accepted and ignored) */
function token_get_all(string $code, int $flags = 0): array
{
    return (new __PhpnTokenizer($code))->run();
}

function token_name(int $id): string
{
    return __PhpnTokenizer::NAMES[$id] ?? 'UNKNOWN';
}

/** highlight_string(): the source as HTML, colored with the highlight.* ini settings (zend_highlight()) */
function highlight_string(string $string, bool $return = false): string|true
{
    $color = static fn (string $k, string $d): string => (string)(ini_get("highlight.$k") ?: $d);
    $html = $color('html', '#000000');
    $comment = $color('comment', '#FF8000');
    $default = $color('default', '#0000BB');
    $str = $color('string', '#DD0000');
    $keyword = $color('keyword', '#007700');
    $esc = static fn (string $s): string => str_replace(['&', '<', '>', "\t"], ['&amp;', '&lt;', '&gt;', '    '], $s);
    $out = "<pre><code style=\"color: $html\">";
    $last = $html;
    foreach ((new __PhpnTokenizer($string))->run() as $t) {
        if (is_array($t)) {
            [$id, $text] = $t;
            if ($id === T_WHITESPACE) {
                $out .= $esc($text);
                continue;
            }
            $next = match (true) {
                $id === T_INLINE_HTML => $html,
                $id === T_COMMENT || $id === T_DOC_COMMENT => $comment,
                in_array($id, [T_OPEN_TAG, T_OPEN_TAG_WITH_ECHO, T_CLOSE_TAG, T_LINE, T_FILE, T_DIR, T_TRAIT_C, T_METHOD_C,
                    T_FUNC_C, T_PROPERTY_C, T_NS_C, T_CLASS_C], true) => $default,
                $id === T_ENCAPSED_AND_WHITESPACE || $id === T_CONSTANT_ENCAPSED_STRING => $str,
                $id >= T_LNUMBER && $id <= T_NUM_STRING => $default, // tokens that carry a value
                default => $keyword,
            };
        } else {
            $text = $t;
            $next = $t === '"' ? $str : $keyword;
        }
        if ($next !== $last) {
            if ($last !== $html) {
                $out .= '</span>';
            }
            $last = $next;
            if ($last !== $html) {
                $out .= "<span style=\"color: $last\">";
            }
        }
        $out .= $esc($text);
    }
    if ($last !== $html) {
        $out .= '</span>';
    }
    $out .= '</code></pre>';
    if ($return) {
        return $out;
    }
    echo $out;
    return true;
}

function highlight_file(string $filename, bool $return = false): string|bool
{
    $src = @file_get_contents($filename);
    if ($src === false) {
        __warn_caller('highlight_file(): ' . __phpn_open_reason());
        __warn_caller("highlight_file(): Failed opening '$filename' for highlighting");
        return false;
    }
    return highlight_string($src, $return);
}

/** why the @file_get_contents() before failed: "Failed to open stream: ..." */
function __phpn_open_reason(): string
{
    $m = error_get_last()['message'] ?? '';
    $p = strpos($m, 'Failed to open stream');
    return $p === false ? 'Failed to open stream: No such file or directory' : substr($m, $p);
}

function show_source(string $filename, bool $return = false): string|bool
{
    return highlight_file($filename, $return);
}

/** php_strip_whitespace(): the source without comments, each run of whitespace as one space (zend_strip()) */
function php_strip_whitespace(string $filename): string
{
    $src = @file_get_contents($filename);
    if ($src === false) {
        __warn_caller('php_strip_whitespace(): ' . __phpn_open_reason());
        return '';
    }
    $out = '';
    $space = false;
    $toks = (new __PhpnTokenizer($src))->run();
    for ($i = 0, $n = count($toks); $i < $n; $i++) {
        $t = $toks[$i];
        $id = is_array($t) ? $t[0] : 0;
        if ($id === T_WHITESPACE) {
            if (!$space) {
                $out .= ' ';
                $space = true;
            }
            continue;
        }
        if ($id === T_COMMENT || $id === T_DOC_COMMENT) {
            continue;
        }
        if ($id === T_END_HEREDOC) {
            $out .= $t[1];
            $nx = $toks[++$i] ?? null;
            if ($nx !== null && !(is_array($nx) && $nx[0] === T_WHITESPACE)) {
                $out .= is_array($nx) ? $nx[1] : $nx;
            }
            $out .= "\n";
            $space = true;
            continue;
        }
        $out .= is_array($t) ? $t[1] : $t;
        $space = false;
    }
    return $out;
}
