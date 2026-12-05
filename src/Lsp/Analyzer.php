<?php

declare(strict_types=1);

namespace Phpn\Lsp;

use Phpn\Compiler\Builtins;

/**
 * Type inference over tokens for the editor: the type of the expression before `->`, a variable's type in its scope
 * (parameters, assignments `$x = new Foo`, `$x = $repo->find()`, foreach over `list<Foo>`, catch, `@var`),
 * property/method types (declared or from docblocks). phpn's own TypeInfer adds how a local is stored natively.
 */
final class Analyzer
{
    /** @var array<string, array{0: int, 1: int}>|null phpn builtin function -> [min args, max args] */
    private ?array $builtins = null;
    /** @var array<string, true>|null identifiers the compiler handles itself (intrinsics such as compact, isset) */
    private ?array $intrinsics = null;

    public function __construct(public readonly Index $index)
    {
    }

    // ------------------------------------------------------------------ builtins

    /** @return array<string, array{0: int, 1: int}> */
    public function builtins(): array
    {
        if ($this->builtins === null) {
            $b = Builtins::FUNCS + Builtins::REF_FUNCS;
            foreach (Builtins::MODULE_FUNCS as $fns) {
                $b += $fns;
            }
            foreach (Builtins::ALIASES as $alias => $target) {
                $b[$alias] ??= $b[$target] ?? [0, -1];
            }
            $this->builtins = array_filter($b, fn ($k) => !str_starts_with((string)$k, '__'), ARRAY_FILTER_USE_KEY);
            ksort($this->builtins);
        }
        return $this->builtins;
    }

    /** names the compiler understands without a declaration (quoted identifiers in src/Compiler: intrinsics) */
    public function isKnownFunction(string $lc): bool
    {
        if ($this->intrinsics === null) {
            $this->intrinsics = [];
            foreach (glob($this->index->phpnRoot . '/src/Compiler/*.php') as $f) {
                preg_match_all("/'([a-z_][a-z0-9_]*)'/", (string)file_get_contents($f), $m);
                foreach ($m[1] as $n) {
                    $this->intrinsics[$n] = true;
                }
            }
        }
        return isset($this->builtins()[$lc]) || isset($this->intrinsics[$lc]) || isset($this->index->functions[$lc]);
    }

    /** signature of a builtin: parameters from PHP's reflection when PHP has the function, else from the arity table */
    public function builtinSignature(string $name): array
    {
        $lc = strtolower($name);
        [$min, $max] = $this->builtins()[$lc] ?? [0, -1];
        $params = [];
        $ret = null;
        $target = Builtins::ALIASES[$lc] ?? $lc;
        if (function_exists($target)) {
            $rf = new \ReflectionFunction($target);
            foreach ($rf->getParameters() as $p) {
                $text = ($p->hasType() ? $p->getType() . ' ' : '') . ($p->isPassedByReference() ? '&' : '') . ($p->isVariadic() ? '...' : '') . '$' . $p->getName();
                if ($p->isDefaultValueAvailable()) {
                    try {
                        $text .= ' = ' . ($p->isDefaultValueConstant() ? $p->getDefaultValueConstantName() : var_export($p->getDefaultValue(), true));
                    } catch (\ReflectionException) {
                    }
                } elseif ($p->isOptional() && !$p->isVariadic()) {
                    $text .= ' = ?';
                }
                $params[] = ['name' => $p->getName(), 'text' => str_replace(["\n", 'NULL', 'array (\n)'], ['', 'null', '[]'], $text),
                    'type' => $p->hasType() ? (string)$p->getType() : null];
            }
            $ret = $rf->hasReturnType() ? (string)$rf->getReturnType() : ($rf->hasTentativeReturnType() ? (string)$rf->getTentativeReturnType() : null);
        } else {
            $n = $max < 0 ? max($min, 1) : $max;
            for ($i = 0; $i < $n; $i++) {
                $text = '$arg' . ($i + 1);
                if ($max < 0 && $i === $n - 1) {
                    $text = '...' . $text;
                } elseif ($i >= $min) {
                    $text .= ' = ?';
                }
                $params[] = ['name' => 'arg' . ($i + 1), 'text' => $text, 'type' => null];
            }
        }
        return ['name' => $name, 'params' => $params, 'paramsText' => '(' . implode(', ', array_column($params, 'text')) . ')',
            'returnType' => $ret, 'kind' => 'builtin', 'doc' => null];
    }

    // ------------------------------------------------------------------ types

    /** class FQN out of a type string (`?Foo`, `Foo|null`, `static`), or null for scalars/unknown */
    public function classOf(?string $type, ?string $self = null): ?string
    {
        if ($type === null) {
            return null;
        }
        foreach (preg_split('/[|&]/', ltrim($type, '?')) as $part) {
            $part = trim($part, " ()\\");
            $lc = strtolower($part);
            if (in_array($lc, ['self', 'static', '$this'], true)) {
                return $self;
            }
            if ($lc === 'parent') {
                return $self !== null ? ($this->index->cls($self)['parent'] ?? null) : null;
            }
            if ($part === '' || str_contains($part, '<') || str_ends_with($part, '[]') || in_array($lc, Scanner::SCALARS, true)) {
                continue;
            }
            return $part;
        }
        return null;
    }

    /** element type of `list<Foo>`, `array<int, Foo>`, `Foo[]`, `iterable<Foo>`, `Collection<Foo>` */
    public static function elementType(?string $type): ?string
    {
        if ($type === null) {
            return null;
        }
        $type = ltrim(trim($type), '?');
        if (preg_match('/^([\\\\\w]+)\[\]$/', $type, $m)) {
            return $m[1];
        }
        if (preg_match('/<(?:[^,<>]+,\s*)?([^<>]+)>$/', $type, $m)) {
            return trim($m[1]);
        }
        return null;
    }

    public function findClass(?string $name): ?array
    {
        if ($name === null || $name === '') {
            return null;
        }
        return $this->index->cls($name) ?? $this->index->byShort(substr(strrchr('\\' . $name, '\\'), 1));
    }

    /** innermost function scope containing token $i (null = top level) */
    public function scopeAt(Scanner $s, int $i): ?array
    {
        $this->scopeMaps ??= new \WeakMap();
        if (!isset($this->scopeMaps[$s])) {
            // token index -> innermost scope: paint outer scopes first, inner ones over them
            $map = [];
            $order = array_keys($s->scopes);
            usort($order, fn ($a, $b) => $s->scopes[$a]['start'] <=> $s->scopes[$b]['start'] ?: $s->scopes[$b]['end'] <=> $s->scopes[$a]['end']);
            foreach ($order as $k) {
                $sc = $s->scopes[$k];
                for ($j = $sc['start'] + 1; $j <= $sc['end']; $j++) {
                    $map[$j] = $k;
                }
            }
            $this->scopeMaps[$s] = $map;
        }
        $k = $this->scopeMaps[$s][$i] ?? null;
        return $k === null ? null : $s->scopes[$k];
    }

    private ?\WeakMap $scopeMaps = null;

    /** the class whose body contains token $i */
    public function classAt(Scanner $s, int $i): ?string
    {
        $sc = $this->scopeAt($s, $i);
        if ($sc !== null && $sc['class'] !== null) {
            return $sc['class'];
        }
        [$line] = $s->lc($s->toks[$i]->pos ?? 0);
        $best = null;
        foreach ($s->classes as $c) {
            if ($c['line'] <= $line && ($c['endLine'] === null || $c['endLine'] >= $line)) {
                $best = $c['name'];
            }
        }
        return $best;
    }

    public function matchBack(Scanner $s, int $i): int
    {
        $close = $s->toks[$i]->text;
        $open = [')' => '(', ']' => '[', '}' => '{'][$close];
        $d = 0;
        for ($j = $i; $j >= 0; $j--) {
            $tx = $s->toks[$j]->text;
            if ($tx === $close) {
                $d++;
            } elseif ($tx === $open || ($open === '{' && ($s->toks[$j]->id === T_CURLY_OPEN || $s->toks[$j]->id === T_DOLLAR_OPEN_CURLY_BRACES))) {
                if (--$d === 0) {
                    return $j;
                }
            }
        }
        return 0;
    }

    private static function isName(?\PhpToken $t): bool
    {
        return $t !== null && in_array($t->id, [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_NAME_RELATIVE, T_STATIC, T_ARRAY, T_LIST, T_PRINT, T_EMPTY, T_ISSET, T_UNSET, T_EVAL, T_EXIT, T_INCLUDE, T_REQUIRE, T_CLASS, T_FN, T_MATCH, T_DEFAULT], true);
    }

    /**
     * Type of the expression ending at token $i.
     * @param ?\Closure(string, int): ?string $vars variable resolver override (templates)
     */
    public function exprType(Scanner $s, int $i, ?\Closure $vars = null, int $depth = 0): ?string
    {
        if ($i < 0 || $depth > 12 || !isset($s->toks[$i])) {
            return null;
        }
        $t = $s->toks[$i];
        $prev = $s->toks[$i - 1] ?? null;
        $self = $this->classAt($s, $i);
        switch (true) {
            case $t->id === T_VARIABLE:
                if ($t->text === '$this') {
                    return $self ?? ($vars !== null ? $vars('this', $i) : null);
                }
                return $vars !== null ? $vars(substr($t->text, 1), $i) : $this->varType($s, substr($t->text, 1), $i, $depth + 1);
            case $t->id === T_CONSTANT_ENCAPSED_STRING || $t->text === '"' || $t->id === T_END_HEREDOC:
                return 'string';
            case $t->id === T_LNUMBER:
                return 'int';
            case $t->id === T_DNUMBER:
                return 'float';
            case $t->text === ')':
                $open = $this->matchBack($s, $i);
                $callee = $s->toks[$open - 1] ?? null;
                if (self::isName($callee)) {
                    $before = $s->toks[$open - 2] ?? null;
                    if ($before !== null && ($before->id === T_OBJECT_OPERATOR || $before->id === T_NULLSAFE_OBJECT_OPERATOR)) {
                        $base = $this->exprType($s, $open - 3, $vars, $depth + 1);
                        $cls = $this->classOf($base, $self);
                        $m = $cls !== null ? $this->index->method($cls, $callee->text) : null;
                        return $m !== null ? $this->bindSelf($m['returnType'], $cls) : null;
                    }
                    if ($before !== null && $before->id === T_DOUBLE_COLON) {
                        $cls = $this->staticClass($s, $open - 3, $vars, $depth);
                        $m = $cls !== null ? $this->index->method($cls, $callee->text) : null;
                        return $m !== null ? $this->bindSelf($m['returnType'], $cls) : null;
                    }
                    if ($before !== null && $before->id === T_NEW) {
                        return $this->className($s, $callee->text, $open - 1, $self);
                    }
                    $f = $this->index->func($callee->text, $s->nsAt($open - 1), $s->useFns);
                    if ($f !== null) {
                        return $f['returnType'];
                    }
                    if (isset($this->builtins()[strtolower($callee->text)])) {
                        return $this->builtinSignature($callee->text)['returnType'];
                    }
                    return null;
                }
                // (expr)
                return $this->exprType($s, $i - 1, $vars, $depth + 1);
            case $t->text === ']':
                $open = $this->matchBack($s, $i);
                $before = $s->toks[$open - 1] ?? null;
                if ($before === null || in_array($before->text, ['=', '(', ',', '[', 'return', '=>', '??', '?', ':'], true) || $before->id === T_RETURN || $before->id === T_DOUBLE_ARROW) {
                    return 'array';
                }
                return self::elementType($this->exprType($s, $open - 1, $vars, $depth + 1));
            case self::isName($t):
                $lc = strtolower($t->text);
                if ($prev !== null && ($prev->id === T_OBJECT_OPERATOR || $prev->id === T_NULLSAFE_OBJECT_OPERATOR)) {
                    $cls = $this->classOf($this->exprType($s, $i - 2, $vars, $depth + 1), $self);
                    $p = $cls !== null ? $this->index->prop($cls, $t->text) : null;
                    return $p !== null ? $this->bindSelf($p['type'], $cls) : null;
                }
                if ($prev !== null && $prev->id === T_DOUBLE_COLON) {
                    $cls = $this->staticClass($s, $i - 2, $vars, $depth);
                    if ($lc === 'class') {
                        return 'string';
                    }
                    $k = $cls !== null ? $this->index->constant($cls, $t->text) : null;
                    return $k !== null && !empty($k['case']) ? $cls : null;
                }
                if ($prev !== null && $prev->id === T_NEW) {
                    return $this->className($s, $t->text, $i, $self);
                }
                return match ($lc) { 'true', 'false' => 'bool', 'null' => 'null', default => null };
        }
        return null;
    }

    private function bindSelf(?string $type, ?string $cls): ?string
    {
        if ($type === null || $cls === null) {
            return $type;
        }
        return preg_replace('/\b(static|self|\$this)\b/i', $cls, $type);
    }

    private function className(Scanner $s, string $name, int $i, ?string $self): ?string
    {
        $lc = strtolower($name);
        if ($lc === 'self' || $lc === 'static') {
            return $self;
        }
        if ($lc === 'parent') {
            return $self !== null ? ($this->index->cls($self)['parent'] ?? null) : null;
        }
        $fqn = $s->resolveClass($name, $i);
        if ($this->index->cls($fqn) === null && ($c = $this->index->byShort($name)) !== null) {
            return $c['name'];
        }
        return $fqn;
    }

    /** the class on the left of `::` ending at token $i */
    public function staticClass(Scanner $s, int $i, ?\Closure $vars = null, int $depth = 0): ?string
    {
        $t = $s->toks[$i] ?? null;
        if ($t === null) {
            return null;
        }
        $self = $this->classAt($s, $i);
        if (self::isName($t)) {
            return $this->className($s, $t->text, $i, $self);
        }
        return $this->classOf($this->exprType($s, $i, $vars, $depth + 1), $self);
    }

    /** type of $name at token $i: parameters, the last assignment before it, foreach, catch, @var, closure use */
    public function varType(Scanner $s, string $name, int $i, int $depth = 0): ?string
    {
        if ($depth > 10) {
            return null;
        }
        $sc = $this->scopeAt($s, $i);
        $start = $sc['start'] ?? -1;
        $self = $sc['class'] ?? $this->classAt($s, max(0, $i));
        // nested function scopes inside this one are skipped
        $nested = array_filter($s->scopes, fn ($o) => $o['start'] > $start && $o['end'] < $i && ($sc === null || $o['end'] <= $sc['end']));
        // the assignment the cursor is on counts too: `$x = new Foo` (hover on $x)
        $first = ($s->toks[$i]->text ?? '') === '$' . $name && ($s->toks[$i + 1]->text ?? '') === '=' ? $i : $i - 1;
        for ($j = $first; $j > $start; $j--) {
            foreach ($nested as $o) {
                if ($j > $o['decl'] && $j <= $o['end']) {
                    $j = $o['decl'];
                    continue 2;
                }
            }
            $t = $s->toks[$j];
            if ($t->id !== T_VARIABLE || $t->text !== '$' . $name) {
                continue;
            }
            // @var on the statement
            if ($t->doc !== null && preg_match('/@var\s+(\S+)(?:\s+\$(\w+))?/', $t->doc, $m) && (($m[2] ?? '') === '' || $m[2] === $name)) {
                return $s->resolveType($m[1], $j);
            }
            $next = $s->toks[$j + 1] ?? null;
            if ($next !== null && $next->text === '=' ) {
                $end = $this->statementEnd($s, $j + 2, $j === $i ? PHP_INT_MAX : $i);
                if ($end > $j + 1) {
                    $ty = $this->exprType($s, $end, null, $depth + 1);
                    if ($ty !== null) {
                        return $ty;
                    }
                }
                continue;
            }
            $p = $s->toks[$j - 1] ?? null;
            // foreach (EXPR as $v) / as $k => $v
            if ($p !== null && ($p->id === T_AS || ($p->id === T_DOUBLE_ARROW && ($s->toks[$j - 3]->id ?? 0) === T_AS))) {
                $asIdx = $p->id === T_AS ? $j - 1 : $j - 3;
                if ($p->id === T_DOUBLE_ARROW || ($s->toks[$j + 1]->id ?? 0) !== T_DOUBLE_ARROW) {
                    return self::elementType($this->exprType($s, $asIdx - 1, null, $depth + 1));
                }
                return null; // the key
            }
            // catch (Foo $e)
            if ($p !== null && self::isName($p) && ($s->toks[$j - 2]->text ?? '') === '(' && ($s->toks[$j - 3]->id ?? 0) === T_CATCH) {
                return $s->resolveClass($p->text, $j);
            }
        }
        if ($sc !== null) {
            foreach ($sc['params'] as $p) {
                if ($p['name'] === $name) {
                    return $p['type'] !== null ? $this->bindSelf($p['type'], $self) : null;
                }
            }
            // closure use ($x) / arrow fn: look outside
            if ($sc['kind'] === 'closure' && ($sc['arrow'] || in_array($name, $sc['uses'], true))) {
                return $this->varType($s, $name, $sc['decl'], $depth + 1);
            }
        }
        return null;
    }

    /** last token of the expression starting at $from (stops at ; or , or a closing bracket at depth 0, and before $limit) */
    private function statementEnd(Scanner $s, int $from, int $limit): int
    {
        $d = 0;
        $n = count($s->toks);
        for ($k = $from; $k < $n && $k < $limit; $k++) {
            $tx = $s->toks[$k]->text;
            if (in_array($tx, ['(', '[', '{'], true) || $s->toks[$k]->id === T_CURLY_OPEN) {
                $d++;
            } elseif (in_array($tx, [')', ']', '}'], true)) {
                if ($d === 0) {
                    return $k - 1;
                }
                $d--;
            } elseif ($d === 0 && ($tx === ';' || $tx === ',')) {
                return $k - 1;
            }
        }
        return $k - 1;
    }

    /** variables visible at token $i: name => type (null = unknown) */
    public function variablesAt(Scanner $s, int $i): array
    {
        $sc = $this->scopeAt($s, $i);
        $start = $sc['start'] ?? -1;
        $end = $sc['end'] ?? count($s->toks) - 1;
        $out = [];
        if ($sc !== null) {
            foreach ($sc['params'] as $p) {
                $out[$p['name']] = $p['type'];
            }
            foreach ($sc['uses'] as $u) {
                $out[$u] ??= null;
            }
            if ($sc['class'] !== null && !$sc['static']) {
                $out['this'] = $sc['class'];
            }
        }
        for ($j = $start + 1; $j <= $end && $j < count($s->toks); $j++) {
            $inner = $this->scopeAt($s, $j);
            if (($inner['start'] ?? -1) !== $start) {
                continue;
            }
            $t = $s->toks[$j];
            if ($t->id === T_VARIABLE && $t->text !== '$this') {
                $out[substr($t->text, 1)] ??= null;
            }
        }
        return $out;
    }

    /**
     * phpn's own inference for a function's locals: 'i' (native int64_t), 'f' (double), 'n' (int-or-float kept in
     * a register) — from Phpn\Compiler\TypeInfer, run on phpn's AST of the function.
     */
    public function nativeKinds(string $text, string $file, int $declLine): array
    {
        try {
            $tokens = (new \Phpn\Lexer($text, $file))->tokenize();
            $ast = (new \Phpn\Parser($tokens, $file))->parseProgram();
        } catch (\Throwable) {
            return [];
        }
        $fn = null;
        $walk = function ($nodes) use (&$walk, &$fn, $declLine): void {
            foreach ((array)$nodes as $n) {
                if ($fn !== null) {
                    return;
                }
                if (($n instanceof \Phpn\Ast\FunctionDecl || $n instanceof \Phpn\Ast\MethodDecl) && abs($n->line - $declLine) <= 1) {
                    $fn = $n;
                    return;
                }
                if ($n instanceof \Phpn\Ast\ClassDecl) {
                    $walk($n->methods);
                } elseif ($n instanceof \Phpn\Ast\Namespace_ && $n->body !== null) {
                    $walk($n->body);
                }
            }
        };
        $walk($ast);
        if ($fn === null || $fn->body === null) {
            return [];
        }
        try {
            return (new \Phpn\Compiler\TypeInfer(fn () => null))->analyze($fn->params, $fn->body, []);
        } catch (\Throwable) {
            return [];
        }
    }
}
