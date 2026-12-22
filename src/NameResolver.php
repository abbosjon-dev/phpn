<?php

declare(strict_types=1);

namespace Phpn;

use Phpn\Ast as A;

/**
 * Resolves namespaced names to fully-qualified names (following PHP's rules):
 *  - classes: use aliases, then the current namespace prefix
 *  - functions/constants: inside a namespace first ns\name, otherwise the global name (fallback)
 */
final class NameResolver
{
    private string $ns = '';
    /** @var array<string, string> lowercase alias => fully-qualified name */
    private array $useClass = [];
    private array $useFn = [];
    /** @var array<string, string> constant aliases are case-sensitive */
    private array $useConst = [];

    public function __construct(private readonly string $file)
    {
    }

    /**
     * @param A\Stmt[] $stmts
     * @return A\Stmt[] list with namespace blocks flattened
     */
    public function resolve(array $stmts): array
    {
        $out = [];
        foreach ($stmts as $s) {
            if ($s instanceof A\Namespace_) {
                $this->enter($s->name);
                if ($s->body !== null) {
                    foreach ($s->body as $b) {
                        $out[] = $this->stmt($b);
                    }
                    $this->enter('');
                }
                continue;
            }
            $out[] = $this->stmt($s);
        }
        return $out;
    }

    private function enter(string $ns): void
    {
        $this->ns = $ns;
        $this->useClass = $this->useFn = $this->useConst = [];
    }

    private function error(string $msg, A\Node $n): never
    {
        throw new CompileError($msg, $this->file, $n->line);
    }

    private function stmt(A\Stmt $s): A\Stmt
    {
        if ($s instanceof A\Namespace_) {
            $this->error('Namespace declarations cannot be nested', $s);
        }
        if ($s instanceof A\Use_) {
            foreach ($s->items as [$name, $alias, $kind]) {
                $name = ltrim($name, '\\');
                if ($kind === 'function') {
                    $this->useFn[strtolower($alias)] = $name;
                } elseif ($kind === 'const') {
                    $this->useConst[$alias] = $name;
                } else {
                    $lc = strtolower($alias);
                    if (isset($this->useClass[$lc]) && $this->useClass[$lc] !== $name) {
                        $this->error("Cannot use $name as $alias because the name is already in use", $s);
                    }
                    $this->useClass[$lc] = $name;
                }
            }
            $nop = new A\Nop();
            $nop->line = $s->line;
            return $nop;
        }
        $this->visit($s);
        return $s;
    }

    private function prefix(string $name): string
    {
        return $this->ns === '' ? $name : $this->ns . '\\' . $name;
    }

    public function resolveClass(string $name): string
    {
        if ($name === '' || $name[0] === '\\') {
            return ltrim($name, '\\');
        }
        $lc = strtolower($name);
        if (in_array($lc, ['self', 'static', 'parent'], true)) {
            return $name;
        }
        if (str_starts_with($lc, 'namespace\\')) {
            return $this->prefix(substr($name, 10)); // namespace\Foo is relative to the current namespace
        }
        $parts = explode('\\', $name);
        $first = strtolower($parts[0]);
        if (isset($this->useClass[$first])) {
            $parts[0] = $this->useClass[$first];
            return implode('\\', $parts);
        }
        return $this->prefix($name);
    }

    /** @return array{0: string, 1: ?string} [name, fallback] */
    private function resolveFn(string $name, bool $isConst): array
    {
        if ($name[0] === '\\') {
            return [substr($name, 1), null];
        }
        if (str_contains($name, '\\')) {
            return [$this->resolveClass($name), null];
        }
        if ($isConst) {
            if (isset($this->useConst[$name])) {
                return [$this->useConst[$name], null];
            }
        } elseif (isset($this->useFn[strtolower($name)])) {
            return [$this->useFn[strtolower($name)], null];
        }
        if ($this->ns === '') {
            return [$name, null];
        }
        return [$this->prefix($name), $name];
    }

    private const BUILTIN_TYPES = ['int', 'float', 'string', 'bool', 'false', 'true', 'null', 'array', 'iterable', 'callable',
        'object', 'mixed', 'void', 'never', 'self', 'static', 'parent'];

    private function resolveType(?string $type): ?string
    {
        if ($type === null) {
            return null;
        }
        $nullable = str_starts_with($type, '?');
        $parts = explode('|', ltrim($type, '?'));
        foreach ($parts as &$p) {
            if (!in_array(strtolower($p), self::BUILTIN_TYPES, true)) {
                $p = $this->resolveClass($p);
            }
        }
        unset($p);
        return ($nullable ? '?' : '') . implode('|', $parts);
    }

    private function visit(mixed $node): void
    {
        if (is_array($node)) {
            foreach ($node as $n) {
                $this->visit($n);
            }
            return;
        }
        if (!$node instanceof A\Node) {
            return;
        }
        if ($node->attrList !== null) {
            foreach ($node->attrList->all() as $at) {
                $at->name = ltrim($this->resolveClass($at->name), '\\');
                $this->visit($at->args);
            }
        }
        switch (true) {
            case $node instanceof A\ClassDecl:
                // an anonymous class is not in the namespace: "Parent@anonymous" names the resolved parent (as PHP)
                $anon = strpos($node->name, "@anonymous\0");
                if ($anon === false) {
                    $node->name = $this->prefix($node->name);
                }
                if ($node->parent !== null) {
                    $node->parent = $this->resolveClass($node->parent);
                }
                $node->interfaces = array_map(fn ($i) => $this->resolveClass($i), $node->interfaces);
                $node->traits = array_map(fn ($t) => $this->resolveClass($t), $node->traits);
                if ($anon !== false) {
                    $node->name = ltrim($node->parent ?? ($node->interfaces[0] ?? 'class'), '\\') . substr($node->name, $anon);
                }
                foreach ($node->traitRules as $i => $r) {
                    if ($r[1] !== null) {
                        $node->traitRules[$i][1] = $this->resolveClass($r[1]);
                    }
                    if ($r[0] === 'insteadof') {
                        $node->traitRules[$i][3] = array_map(fn ($t) => $this->resolveClass($t), $r[3]);
                    }
                }
                break;
            case $node instanceof A\FunctionDecl:
                if ($this->ns !== '' && strtolower($node->name) === 'assert') {
                    $this->error('Defining a custom assert() function is not allowed, as the function has special semantics', $node);
                }
                $node->name = $this->prefix($node->name);
                $node->returnType = $this->resolveType($node->returnType);
                break;
            case $node instanceof A\Closure:
                $node->ns = $this->ns;
                $node->returnType = $this->resolveType($node->returnType);
                break;
            case $node instanceof A\MethodDecl:
                $node->returnType = $this->resolveType($node->returnType);
                break;
            case $node instanceof A\ConstDecl:
                foreach ($node->consts as $i => [$n, $_]) {
                    $node->consts[$i][0] = $this->prefix($n);
                }
                break;
            case $node instanceof A\New_:
            case $node instanceof A\StaticCall:
            case $node instanceof A\StaticPropFetch:
            case $node instanceof A\ClassConstFetch:
            case $node instanceof A\DynClassConstFetch:
            case $node instanceof A\Instanceof_:
                if ($node instanceof A\New_ && $node->anonClass !== null) {
                    // named when its declaration is visited (below)
                } elseif (is_string($node->class)) {
                    $node->class = $this->resolveClass($node->class);
                }
                break;
            case $node instanceof A\CatchClause:
                $node->types = array_map(fn ($t) => $this->resolveClass($t), $node->types);
                break;
            case $node instanceof A\Call:
                [$node->name, $node->fallback] = $this->resolveFn($node->name, false);
                break;
            case $node instanceof A\ConstFetch:
                [$node->name, $node->fallback] = $this->resolveFn($node->name, true);
                break;
            case $node instanceof A\Param:
            case $node instanceof A\PropDecl:
                $node->type = $this->resolveType($node->type);
                break;
            case $node instanceof A\MagicConst:
                if ($node->name === '__namespace__') {
                    $node->resolved = $this->ns;
                }
                break;
        }
        foreach (get_object_vars($node) as $k => $v) {
            if ($k !== 'line' && $k !== 'fileIdx' && (is_array($v) || $v instanceof A\Node)) {
                $this->visit($v);
            }
        }
        if ($node instanceof A\New_ && $node->anonClass !== null) {
            $node->class = $node->anonClass->name;
        }
    }
}
