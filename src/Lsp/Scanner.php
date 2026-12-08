<?php

declare(strict_types=1);

namespace Phpn\Lsp;

/** PHP token with the docblock that precedes it */
class Tok extends \PhpToken
{
    public ?string $doc = null;
}

/**
 * Declarations of one PHP file with exact positions: namespace, use imports, classes (methods, properties, constants,
 * enum cases), functions, function body ranges. Tolerant of half-typed code (works on PHP's own tokenizer: an editor
 * buffer is rarely valid PHP while you type). phpn's own Lexer/Parser are used for diagnostics.
 *
 * Positions are 0-based lines and byte columns; Server converts columns to UTF-16 for the protocol.
 */
final class Scanner
{
    public const SCALARS = ['int', 'float', 'string', 'bool', 'array', 'mixed', 'void', 'null', 'callable', 'iterable',
        'object', 'never', 'false', 'true', 'self', 'static', 'parent', 'resource', 'list', 'integer', 'boolean', 'double'];

    /** @var list<Tok> significant tokens (no whitespace/comments) */
    public array $toks = [];
    public string $ns = '';
    /** @var array<string, string> lowercase alias -> FQN */
    public array $uses = [];
    /** @var array<string, string> lowercase alias -> FQN (use function) */
    public array $useFns = [];
    /** @var list<array> */
    public array $classes = [];
    /** @var list<array> */
    public array $functions = [];
    /** @var list<array{start: int, end: int, kind: string, class: ?string, sym: ?array, params: list<array>}> token index ranges of function bodies */
    public array $scopes = [];
    /** @var list<int> byte offset of each line start */
    public array $lineStarts = [0];
    /** @var list<array{ns: string, start: int}> namespace switches by token index */
    private array $nsAt = [];

    public function __construct(public readonly string $file, public readonly string $text, bool $inCode = false)
    {
        $len = strlen($text);
        for ($i = 0; $i < $len; $i++) {
            if ($text[$i] === "\n") {
                $this->lineStarts[] = $i + 1;
            }
        }
        $all = Tok::tokenize($inCode ? "<?php " . $text : $text);
        $shift = $inCode ? 6 : 0;
        $doc = null;
        foreach ($all as $t) {
            if ($t->id === T_WHITESPACE || $t->id === T_COMMENT || $t->id === T_OPEN_TAG) {
                continue;
            }
            if ($shift) {
                $t->pos -= $shift;
            }
            if ($t->id === T_DOC_COMMENT) {
                $doc = $t->text;
                continue;
            }
            $t->doc = $doc;
            $doc = null;
            $this->toks[] = $t;
        }
        $this->scan();
    }

    /** [line, col] (0-based, byte column) of a byte offset */
    public function lc(int $pos): array
    {
        $lo = 0;
        $hi = count($this->lineStarts) - 1;
        while ($lo < $hi) {
            $mid = ($lo + $hi + 1) >> 1;
            if ($this->lineStarts[$mid] <= $pos) {
                $lo = $mid;
            } else {
                $hi = $mid - 1;
            }
        }
        return [$lo, $pos - $this->lineStarts[$lo]];
    }

    public function offset(int $line, int $col): int
    {
        return ($this->lineStarts[$line] ?? strlen($this->text)) + $col;
    }

    /** index of the significant token containing (or ending right at) the byte offset */
    public function tokenAt(int $pos): ?int
    {
        $lo = 0;
        $hi = count($this->toks) - 1;
        $best = null;
        while ($lo <= $hi) {
            $mid = ($lo + $hi) >> 1;
            if ($this->toks[$mid]->pos <= $pos) {
                $best = $mid;
                $lo = $mid + 1;
            } else {
                $hi = $mid - 1;
            }
        }
        if ($best === null) {
            return null;
        }
        $t = $this->toks[$best];
        return $pos <= $t->pos + strlen($t->text) ? $best : null;
    }

    /** last significant token that starts before the offset */
    public function tokenBefore(int $pos): ?int
    {
        $best = null;
        foreach ($this->toks as $i => $t) {
            if ($t->pos >= $pos) {
                break;
            }
            $best = $i;
        }
        return $best;
    }

    public function nsAt(int $tok): string
    {
        $ns = '';
        foreach ($this->nsAt as $n) {
            if ($n['start'] <= $tok) {
                $ns = $n['ns'];
            }
        }
        return $ns;
    }

    /** class name as written -> FQN (scalars and self/static/parent stay lowercase) */
    public function resolveClass(string $name, ?int $tok = null): string
    {
        if ($name === '') {
            return '';
        }
        if ($name[0] === '\\') {
            return ltrim($name, '\\');
        }
        $lc = strtolower($name);
        if (in_array($lc, self::SCALARS, true)) {
            return $lc;
        }
        $first = strtolower(explode('\\', $name)[0]);
        if (isset($this->uses[$first])) {
            $rest = substr($name, strlen($first));
            return $this->uses[$first] . $rest;
        }
        if (str_starts_with($lc, 'namespace\\')) {
            $name = substr($name, 10);
        }
        $ns = $tok === null ? $this->ns : $this->nsAt($tok);
        return $ns === '' ? $name : "$ns\\$name";
    }

    /** a type expression (`?Foo`, `A|B`, `list<Foo>`, `Foo[]`) with class names resolved */
    public function resolveType(?string $type, ?int $tok = null): ?string
    {
        if ($type === null || trim($type) === '') {
            return null;
        }
        return preg_replace_callback('/\\\\?[A-Za-z_][\w\\\\]*/', function ($m) use ($tok) {
            $lc = strtolower($m[0]);
            if (in_array($lc, self::SCALARS, true) || in_array($lc, ['non-empty-string', 'positive-int', 'class-string', 'key-of', 'value-of'], true)) {
                return $m[0];
            }
            return $this->resolveClass($m[0], $tok);
        }, trim($type));
    }

    private static function isName(\PhpToken $t): bool
    {
        return $t->id === T_STRING || $t->id === T_NAME_QUALIFIED || $t->id === T_NAME_FULLY_QUALIFIED || $t->id === T_NAME_RELATIVE;
    }

    private static function isOpen(\PhpToken $t): bool
    {
        return $t->text === '{' || $t->id === T_CURLY_OPEN || $t->id === T_DOLLAR_OPEN_CURLY_BRACES;
    }

    /** index of the matching closing brace/paren for the opener at $i (or the last token) */
    public function matching(int $i): int
    {
        $open = $this->toks[$i]->text;
        $close = ['(' => ')', '[' => ']', '{' => '}'][$open] ?? '}';
        $depth = 0;
        $n = count($this->toks);
        for ($j = $i; $j < $n; $j++) {
            $t = $this->toks[$j];
            if ($t->text === $open || ($open === '{' && self::isOpen($t))) {
                $depth++;
            } elseif ($t->text === $close) {
                $depth--;
                if ($depth === 0) {
                    return $j;
                }
            }
        }
        return $n - 1;
    }

    private function sym(string $name, \PhpToken $at, ?string $doc): array
    {
        [$line, $col] = $this->lc($at->pos);
        return ['name' => $name, 'file' => $this->file, 'line' => $line, 'col' => $col, 'len' => strlen($at->text), 'doc' => $doc];
    }

    private function scan(): void
    {
        $t = $this->toks;
        $n = count($t);
        $classStack = []; // [depth at which the class body closes, class index]
        $depth = 0;
        for ($i = 0; $i < $n; $i++) {
            $tok = $t[$i];
            $id = $tok->id;
            if (self::isOpen($tok)) {
                $depth++;
                continue;
            }
            if ($tok->text === '}') {
                $depth--;
                if ($classStack && end($classStack)[0] === $depth) {
                    [$d, $ci] = array_pop($classStack);
                    $this->classes[$ci]['endLine'] = $this->lc($tok->pos)[0];
                }
                continue;
            }
            $inClass = $classStack && end($classStack)[0] === $depth - 1;
            if ($id === T_NAMESPACE && isset($t[$i + 1]) && (self::isName($t[$i + 1]) || $t[$i + 1]->text === '{' || $t[$i + 1]->text === ';')) {
                $this->ns = self::isName($t[$i + 1]) ? $t[$i + 1]->text : '';
                $this->nsAt[] = ['ns' => $this->ns, 'start' => $i];
                $this->uses = [];
                continue;
            }
            if ($id === T_USE && $depth === ($this->ns !== '' && $this->hasBracedNs() ? 1 : 0) && !$inClass) {
                $i = $this->scanUse($i);
                continue;
            }
            if ($id === T_USE && $inClass) {
                // trait use
                for ($j = $i + 1; $j < $n && $t[$j]->text !== ';' && $t[$j]->text !== '{'; $j++) {
                    if (self::isName($t[$j])) {
                        $this->classes[end($classStack)[1]]['traits'][] = $this->resolveClass($t[$j]->text, $j);
                    }
                }
                continue;
            }
            if (in_array($id, [T_CLASS, T_INTERFACE, T_TRAIT, T_ENUM], true)) {
                $prev = $t[$i - 1] ?? null;
                if ($prev !== null && ($prev->id === T_DOUBLE_COLON || $prev->id === T_NEW)) {
                    continue; // Foo::class, new class
                }
                if (!isset($t[$i + 1]) || $t[$i + 1]->id !== T_STRING) {
                    continue;
                }
                $nameTok = $t[$i + 1];
                $fqn = $this->ns === '' ? $nameTok->text : $this->ns . '\\' . $nameTok->text;
                $c = $this->sym($fqn, $nameTok, $this->docBefore($i)) + [
                    'short' => $nameTok->text,
                    'kind' => match ($id) { T_INTERFACE => 'interface', T_TRAIT => 'trait', T_ENUM => 'enum', default => 'class' },
                    'parent' => null, 'interfaces' => [], 'traits' => [], 'methods' => [], 'props' => [], 'consts' => [],
                    'abstract' => ($t[$i - 1]->id ?? 0) === T_ABSTRACT, 'endLine' => null,
                ];
                $j = $i + 2;
                $mode = null;
                for (; $j < $n && $t[$j]->text !== '{'; $j++) {
                    if ($t[$j]->id === T_EXTENDS) {
                        $mode = 'extends';
                    } elseif ($t[$j]->id === T_IMPLEMENTS) {
                        $mode = 'implements';
                    } elseif (self::isName($t[$j]) && $mode !== null) {
                        $r = $this->resolveClass($t[$j]->text, $j);
                        if ($mode === 'extends' && $c['kind'] === 'class') {
                            $c['parent'] = $r;
                        } else {
                            $c['interfaces'][] = $r;
                        }
                    }
                }
                $this->classes[] = $c;
                $classStack[] = [$depth, count($this->classes) - 1];
                $i = $j - 1; // the '{' is counted by the loop
                continue;
            }
            if ($id === T_FUNCTION || $id === T_FN) {
                $i = $this->scanFunction($i, $inClass ? end($classStack)[1] : null, $depth);
                continue;
            }
            if ($inClass && $id === T_CONST) {
                for ($j = $i + 1; $j < $n && $t[$j]->text !== ';'; $j++) {
                    if ($t[$j]->id === T_STRING && ($t[$j + 1]->text ?? '') === '=') {
                        $ci = end($classStack)[1];
                        $this->classes[$ci]['consts'][$t[$j]->text] = $this->sym($t[$j]->text, $t[$j], $this->docBefore($i))
                            + ['value' => $this->sliceUntil($j + 2, [',', ';']), 'class' => $this->classes[$ci]['name']];
                    }
                }
                continue;
            }
            if ($inClass && $id === T_CASE && ($t[$i + 1]->id ?? 0) === T_STRING) {
                $ci = end($classStack)[1];
                $this->classes[$ci]['consts'][$t[$i + 1]->text] = $this->sym($t[$i + 1]->text, $t[$i + 1], $this->docBefore($i))
                    + ['value' => ($t[$i + 2]->text ?? '') === '=' ? $this->sliceUntil($i + 3, [';']) : null, 'case' => true,
                       'class' => $this->classes[$ci]['name']];
                continue;
            }
            if ($inClass && $id === T_VARIABLE) {
                // property: modifiers and an optional type before it
                $mods = [];
                $type = [];
                for ($j = $i - 1; $j >= 0; $j--) {
                    $p = $t[$j];
                    if (in_array($p->id, [T_PUBLIC, T_PROTECTED, T_PRIVATE, T_STATIC, T_READONLY, T_VAR, T_FINAL, T_ABSTRACT], true)) {
                        $mods[] = strtolower($p->text);
                    } elseif (preg_match('/^(public|protected|private)\s*\(\s*set\s*\)$/i', $p->text)) {
                        $mods[] = 'set:' . strtolower($p->text); // PHP 8.4 asymmetric visibility (one token on PHP >= 8.4)
                    } elseif ($p->text === ')' && strtolower($t[$j - 1]->text ?? '') === 'set' && ($t[$j - 2]->text ?? '') === '('
                        && in_array($t[$j - 3]->id ?? 0, [T_PUBLIC, T_PROTECTED, T_PRIVATE], true)) {
                        $mods[] = 'set:' . strtolower($t[$j - 3]->text) . '(set)'; // the same, tokenized by an older PHP
                        $j -= 3;
                    } elseif (self::isName($p) || in_array($p->text, ['?', '|', '&', '(', ')'], true) || $p->id === T_ARRAY || $p->id === T_CALLABLE) {
                        array_unshift($type, $p->text);
                    } else {
                        break;
                    }
                }
                if ($mods === [] && $type === []) {
                    continue;
                }
                $ci = end($classStack)[1];
                $name = substr($tok->text, 1);
                $doc = $this->docBefore($j + 1);
                $declared = $type ? implode('', $type) : null;
                $this->classes[$ci]['props'][$name] = $this->sym($name, $tok, $doc) + [
                    'type' => $this->resolveType(self::docTag($doc, 'var') ?? $declared, $i),
                    'declared' => $this->resolveType($declared, $i),
                    'static' => in_array('static', $mods, true),
                    'vis' => in_array('private', $mods, true) ? 'private' : (in_array('protected', $mods, true) ? 'protected' : 'public'),
                    'readonly' => in_array('readonly', $mods, true),
                    'default' => ($t[$i + 1]->text ?? '') === '=' ? $this->sliceUntil($i + 2, [',', ';']) : null,
                    'class' => $this->classes[$ci]['name'],
                ];
                // `public $a, $b;`
                continue;
            }
        }
    }

    private function hasBracedNs(): bool
    {
        foreach ($this->toks as $i => $t) {
            if ($t->id === T_NAMESPACE) {
                $nx = $this->toks[$i + 1] ?? null;
                $nx2 = $this->toks[$i + 2] ?? null;
                return $nx !== null && ($nx->text === '{' || ($nx2 !== null && $nx2->text === '{'));
            }
        }
        return false;
    }

    private function scanUse(int $i): int
    {
        $t = $this->toks;
        $n = count($t);
        $kind = 'class';
        $j = $i + 1;
        if (($t[$j]->id ?? 0) === T_FUNCTION) {
            $kind = 'function';
            $j++;
        } elseif (($t[$j]->id ?? 0) === T_CONST) {
            $kind = 'const';
            $j++;
        }
        $prefix = '';
        for (; $j < $n && $t[$j]->text !== ';'; $j++) {
            if (self::isName($t[$j])) {
                $name = ltrim($t[$j]->text, '\\');
                if (($t[$j + 1]->text ?? '') === '\\' || str_ends_with($t[$j]->text, '\\')) {
                    $prefix = rtrim($name, '\\') . '\\';
                    continue;
                }
                $full = $prefix . $name;
                $alias = substr(strrchr('\\' . $full, '\\'), 1);
                if (($t[$j + 1]->id ?? 0) === T_AS && isset($t[$j + 2])) {
                    $alias = $t[$j + 2]->text;
                    $j += 2;
                }
                if ($kind === 'function') {
                    $this->useFns[strtolower($alias)] = $full;
                } elseif ($kind === 'class') {
                    $this->uses[strtolower($alias)] = $full;
                }
            } elseif ($t[$j]->text === '}') {
                $prefix = '';
            }
        }
        return $j;
    }

    /** text of tokens from $i until one of the stop tokens at bracket depth 0 */
    private function sliceUntil(int $i, array $stops): string
    {
        $depth = 0;
        $out = '';
        $start = $this->toks[$i]->pos ?? 0;
        $end = $start;
        $n = count($this->toks);
        for ($j = $i; $j < $n; $j++) {
            $tx = $this->toks[$j]->text;
            if ($depth === 0 && in_array($tx, $stops, true)) {
                break;
            }
            if (in_array($tx, ['(', '[', '{'], true)) {
                $depth++;
            } elseif (in_array($tx, [')', ']', '}'], true)) {
                if ($depth === 0) {
                    break;
                }
                $depth--;
            }
            $end = $this->toks[$j]->pos + strlen($tx);
        }
        $out = substr($this->text, $start, max(0, $end - $start));
        return preg_replace('/\s+/', ' ', trim($out));
    }

    /** the docblock attached to the declaration starting at token $i (modifiers and attributes included) */
    private function docBefore(int $i): ?string
    {
        for ($j = $i; $j >= 0; $j--) {
            $tok = $this->toks[$j];
            if ($tok->doc !== null) {
                return $tok->doc;
            }
            if (!in_array($tok->id, [T_PUBLIC, T_PROTECTED, T_PRIVATE, T_STATIC, T_ABSTRACT, T_FINAL, T_READONLY, T_VAR, T_FUNCTION, T_CLASS,
                T_INTERFACE, T_TRAIT, T_ENUM, T_CONST, T_CASE], true) && $j !== $i && !self::isName($tok) && !in_array($tok->text, ['?', '|'], true)) {
                return null;
            }
        }
        return null;
    }

    private function scanFunction(int $i, ?int $ci, int $depth): int
    {
        $t = $this->toks;
        $n = count($t);
        $j = $i + 1;
        if (($t[$j]->text ?? '') === '&') {
            $j++;
        }
        $nameTok = isset($t[$j]) && ($t[$j]->id === T_STRING || ($t[$j]->id !== T_VARIABLE && preg_match('/^\w+$/', $t[$j]->text) && $t[$j]->text !== 'use')) && ($t[$j + 1]->text ?? '') === '('
            ? $t[$j] : null;
        if ($nameTok !== null) {
            $j++;
        }
        if (($t[$j]->text ?? '') !== '(') {
            return $i;
        }
        $close = $this->matching($j);
        $params = $this->params($j, $close);
        $k = $close + 1;
        // closure `use (...)`
        $uses = [];
        if (($t[$k]->id ?? 0) === T_USE && ($t[$k + 1]->text ?? '') === '(') {
            $uc = $this->matching($k + 1);
            for ($u = $k + 2; $u < $uc; $u++) {
                if ($t[$u]->id === T_VARIABLE) {
                    $uses[] = substr($t[$u]->text, 1);
                }
            }
            $k = $uc + 1;
        }
        $ret = null;
        if (($t[$k]->text ?? '') === ':') {
            $rt = [];
            for ($k++; $k < $n && !in_array($t[$k]->text, ['{', ';', '=>'], true); $k++) {
                $rt[] = $t[$k]->text;
            }
            $ret = implode('', $rt);
        }
        $body = null;
        $end = $k;
        if (($t[$k]->text ?? '') === '{') {
            $body = $k;
            $end = $this->matching($k);
        } elseif (($t[$k]->text ?? '') === '=>') {
            // arrow fn: the expression up to ; or , or ) at depth 0
            $body = $k;
            $d = 0;
            for ($end = $k + 1; $end < $n; $end++) {
                $tx = $t[$end]->text;
                if (in_array($tx, ['(', '[', '{'], true)) {
                    $d++;
                } elseif (in_array($tx, [')', ']', '}'], true)) {
                    if ($d === 0) {
                        break;
                    }
                    $d--;
                } elseif ($d === 0 && ($tx === ';' || $tx === ',')) {
                    break;
                }
            }
            $end--;
        }
        $doc = $nameTok !== null ? $this->docBefore($i) : null;
        $paramsText = '(' . implode(', ', array_map(fn ($p) => $p['text'], $params)) . ')';
        $sym = null;
        if ($nameTok !== null && $ci !== null) {
            $mods = [];
            for ($m = $i - 1; $m >= 0 && in_array($t[$m]->id, [T_PUBLIC, T_PROTECTED, T_PRIVATE, T_STATIC, T_ABSTRACT, T_FINAL], true); $m--) {
                $mods[] = strtolower($t[$m]->text);
            }
            $sym = $this->sym($nameTok->text, $nameTok, $doc) + [
                'params' => $this->withDocParams($params, $doc, $i), 'paramsText' => $paramsText,
                'returnType' => $this->resolveType(self::docTag($doc, 'return') ?? $ret, $i), 'declaredReturn' => $ret,
                'static' => in_array('static', $mods, true), 'abstract' => in_array('abstract', $mods, true) || $body === null,
                'vis' => in_array('private', $mods, true) ? 'private' : (in_array('protected', $mods, true) ? 'protected' : 'public'),
                'class' => $this->classes[$ci]['name'], 'kind' => 'method',
            ];
            $this->classes[$ci]['methods'][strtolower($nameTok->text)] = $sym;
            // constructor promotion -> properties
            if (strtolower($nameTok->text) === '__construct') {
                foreach ($params as $p) {
                    if ($p['promote'] !== null) {
                        $this->classes[$ci]['props'][$p['name']] = $this->sym($p['name'], $p['tok'], null) + [
                            'type' => $p['type'], 'declared' => $p['type'], 'static' => false, 'vis' => $p['promote'],
                            'readonly' => $p['readonly'], 'default' => $p['default'], 'class' => $this->classes[$ci]['name'],
                        ];
                    }
                }
            }
        } elseif ($nameTok !== null && $depth <= ($this->hasBracedNs() ? 1 : 0)) {
            $fqn = $this->ns === '' ? $nameTok->text : $this->ns . '\\' . $nameTok->text;
            $sym = $this->sym($fqn, $nameTok, $doc) + [
                'short' => $nameTok->text, 'params' => $this->withDocParams($params, $doc, $i), 'paramsText' => $paramsText,
                'returnType' => $this->resolveType(self::docTag($doc, 'return') ?? $ret, $i), 'declaredReturn' => $ret, 'kind' => 'function',
            ];
            $this->functions[] = $sym;
        }
        if ($body !== null) {
            $this->scopes[] = [
                'start' => $body, 'end' => $end, 'kind' => $nameTok === null ? 'closure' : ($ci !== null ? 'method' : 'function'),
                'class' => $ci !== null ? $this->classes[$ci]['name'] : $this->enclosingClassAt($i), 'sym' => $sym,
                'params' => $params, 'uses' => $uses, 'decl' => $i, 'static' => $sym['static'] ?? false,
                'arrow' => ($t[$body]->text ?? '') === '=>',
            ];
        }
        // continue scanning inside the body (closures, anonymous classes); the class body depth bookkeeping is in scan()
        return $close;
    }

    private function enclosingClassAt(int $i): ?string
    {
        $pos = $this->toks[$i]->pos;
        [$line] = $this->lc($pos);
        $best = null;
        foreach ($this->classes as $c) {
            if ($c['line'] <= $line && ($c['endLine'] === null || $c['endLine'] >= $line)) {
                $best = $c['name'];
            }
        }
        return $best;
    }

    /** @return list<array{name: string, type: ?string, default: ?string, byRef: bool, variadic: bool, text: string, promote: ?string, readonly: bool, tok: \PhpToken}> */
    private function params(int $open, int $close): array
    {
        $t = $this->toks;
        $out = [];
        $cur = [];
        $depth = 0;
        for ($j = $open + 1; $j <= $close; $j++) {
            $tx = $t[$j]->text;
            if ($j === $close || ($depth === 0 && $tx === ',')) {
                if ($cur) {
                    $p = $this->param($cur);
                    if ($p !== null) {
                        $out[] = $p;
                    }
                }
                $cur = [];
                continue;
            }
            if (in_array($tx, ['(', '[', '{'], true)) {
                $depth++;
            } elseif (in_array($tx, [')', ']', '}'], true)) {
                $depth--;
            }
            $cur[] = $j;
        }
        return $out;
    }

    private function param(array $idx): ?array
    {
        $t = $this->toks;
        $var = null;
        foreach ($idx as $k => $j) {
            if ($t[$j]->id === T_VARIABLE) {
                $var = $k;
                break;
            }
        }
        if ($var === null) {
            return null;
        }
        $promote = null;
        $readonly = false;
        $type = [];
        $byRef = $variadic = false;
        for ($k = 0; $k < $var; $k++) {
            $tok = $t[$idx[$k]];
            if (in_array($tok->id, [T_PUBLIC, T_PROTECTED, T_PRIVATE], true)) {
                $promote = strtolower($tok->text);
            } elseif ($tok->id === T_READONLY) {
                $readonly = true;
                $promote ??= 'public';
            } elseif ($tok->text === '&' || $tok->id === T_AMPERSAND_NOT_FOLLOWED_BY_VAR_OR_VARARG || $tok->id === T_AMPERSAND_FOLLOWED_BY_VAR_OR_VARARG) {
                $byRef = true;
            } elseif ($tok->id === T_ELLIPSIS) {
                $variadic = true;
            } elseif ($tok->id !== T_ATTRIBUTE && $tok->text !== ']') {
                $type[] = $tok->text;
            }
        }
        $vt = $t[$idx[$var]];
        $default = null;
        if (isset($idx[$var + 1]) && $t[$idx[$var + 1]]->text === '=') {
            $from = $t[$idx[$var + 2]]->pos ?? 0;
            $last = $t[end($idx)];
            $default = preg_replace('/\s+/', ' ', trim(substr($this->text, $from, $last->pos + strlen($last->text) - $from)));
        }
        $typeText = $type ? implode('', $type) : null;
        $text = ($typeText !== null ? $typeText . ' ' : '') . ($byRef ? '&' : '') . ($variadic ? '...' : '') . $vt->text
            . ($default !== null ? ' = ' . $default : '');
        return ['name' => substr($vt->text, 1), 'type' => $this->resolveType($typeText, $idx[$var]), 'declared' => $typeText,
            'default' => $default, 'byRef' => $byRef, 'variadic' => $variadic, 'text' => $text, 'promote' => $promote,
            'readonly' => $readonly, 'tok' => $vt];
    }

    /** `@param list<Task> $tasks` refines a parameter's type */
    private function withDocParams(array $params, ?string $doc, int $tok): array
    {
        if ($doc === null) {
            return $params;
        }
        preg_match_all('/@param\s+(\S+)\s+(?:\.\.\.)?\$(\w+)/', $doc, $mm, PREG_SET_ORDER);
        foreach ($mm as $m) {
            foreach ($params as &$p) {
                if ($p['name'] === $m[2]) {
                    $p['type'] = $this->resolveType($m[1], $tok);
                }
            }
            unset($p);
        }
        return $params;
    }

    /** type from `@var T`, `@return T` */
    public static function docTag(?string $doc, string $tag): ?string
    {
        if ($doc === null || !preg_match('/@' . $tag . '\s+([^\s*]+(?:<[^>]*>)?)/', $doc, $m)) {
            return null;
        }
        return $m[1];
    }

    /** first paragraph of a docblock, without tags */
    public static function docSummary(?string $doc): string
    {
        if ($doc === null) {
            return '';
        }
        $lines = [];
        foreach (preg_split('/\R/', $doc) as $l) {
            $l = preg_replace('#^\s*(/\*\*|\*/|\*)\s?#', '', $l);
            $l = preg_replace('#\*/\s*$#', '', $l);
            if (str_starts_with(trim($l), '@')) {
                break;
            }
            $lines[] = rtrim($l);
        }
        return trim(implode("\n", $lines));
    }
}
