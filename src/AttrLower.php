<?php

declare(strict_types=1);

namespace Phpn;

use Phpn\Ast as A;

/**
 * Attributes (#[...]) of the program's declarations.
 *
 * Checks what PHP checks at compile time: the targets of the built-in attributes (#[\Attribute] on a function, ...),
 * a built-in attribute that is not repeatable used twice, and unpacking in an argument list.
 *
 * When the program uses Reflection, the attributes are also kept for getAttributes(): __phpn_attr_table() returns
 * every attributed declaration (a key such as "c:foo", "m:foo::bar", "p:foo::x", "k:foo::C", "f:fn", "g:CONST",
 * "l:<file>:<line>" for a closure, "<function key>#<n>" for a parameter) with the list of its attributes:
 * [name, arguments, line]. The arguments are a callable that evaluates them when Reflection asks (as PHP evaluates
 * them lazily): a hidden static method of the class for a class member (so self::, static properties and private
 * constants resolve in the class), otherwise a function. lib/reflection.php reads the table.
 */
final class AttrLower
{
    public const TARGET_NAMES = [1 => 'class', 2 => 'function', 4 => 'method', 8 => 'property', 16 => 'class constant',
        32 => 'parameter', 64 => 'constant'];

    /** the built-in attribute classes: lowercase name => Attribute flags */
    public const INTERNAL = ['attribute' => 1, 'returntypewillchange' => 4, 'allowdynamicproperties' => 1,
        'sensitiveparameter' => 32, 'deprecated' => 87, 'override' => 28, 'nodiscard' => 6, 'delayedtargetvalidation' => 127];

    /** an attributed closure was found (its file and line identify it at run time) */
    public bool $closures = false;

    private int $n = 0;
    /** @var array<string, A\ArrayLit[]> */
    private array $table = [];
    /** @var A\FunctionDecl[] */
    private array $funcs = [];

    /** @param string[] $files the program's files by index; $lower: keep the attributes for Reflection */
    public function __construct(private readonly array $files, private readonly bool $lower)
    {
    }

    /** @param A\Stmt[] $ast @return A\Stmt[] */
    public function run(array $ast): array
    {
        $this->walk($ast, null);
        if (!$this->lower) {
            return $ast;
        }
        $items = [];
        foreach ($this->table as $key => $rows) {
            $items[] = new A\ArrayItem(new A\StrLit($key), new A\ArrayLit(array_map(fn ($r) => new A\ArrayItem(null, $r), $rows)));
        }
        $fn = new A\FunctionDecl('__phpn_attr_table', [], [new A\Return_(new A\ArrayLit($items))]);
        return array_merge($ast, $this->funcs, [$fn]);
    }

    private function walk(mixed $node, ?A\ClassDecl $cls): void
    {
        if (is_array($node)) {
            foreach ($node as $n) {
                $this->walk($n, $cls);
            }
            return;
        }
        if (!$node instanceof A\Node) {
            return;
        }
        if ($node instanceof A\ClassDecl) {
            $this->classDecl($node);
            return;
        }
        if ($node instanceof A\FunctionDecl) {
            $key = 'f:' . strtolower(ltrim($node->name, '\\'));
            $this->record($node->attrList, $key, 2, null, $node);
            $this->params($node->params, $key, null);
            $this->walk($node->body, null);
            return;
        }
        if ($node instanceof A\Closure) {
            $key = 'l:' . ($this->files[$node->fileIdx] ?? '') . ':' . $node->line;
            if ($node->attrList !== null || array_filter($node->params, fn ($p) => $p->attrList !== null)) {
                $this->closures = true;
            }
            $this->record($node->attrList, $key, 2, $cls, $node);
            $this->params($node->params, $key, $cls);
        } elseif ($node instanceof A\ConstDecl && $node->attrList !== null) {
            if (count($node->consts) > 1) {
                throw $this->error('Cannot apply attributes to multiple constants at once', $node->attrList->all()[0], $node);
            }
            foreach ($node->consts as [$name, $_]) {
                $this->record($node->attrList, 'g:' . ltrim($name, '\\'), 64, null, $node);
            }
        }
        foreach (get_object_vars($node) as $k => $v) {
            if ($k !== 'line' && $k !== 'fileIdx' && (is_array($v) || $v instanceof A\Node)) {
                $this->walk($v, $cls);
            }
        }
    }

    private function classDecl(A\ClassDecl $c): void
    {
        $lc = strtolower($c->name);
        $this->record($c->attrList, "c:$lc", 1, $c, $c);
        foreach ($c->consts as $k) {
            $this->record($k->attrList, "k:$lc::" . $k->name, 16, $c, $k);
            $this->walk($k->value, $c);
        }
        foreach ($c->cases as $case) {
            if (($case[3] ?? null) !== null) {
                $this->record($case[3], "k:$lc::" . $case[0], 16, $c, $c);
            }
        }
        foreach ($c->props as $p) {
            $this->record($p->attrList, "p:$lc::" . $p->name, 8, $c, $p);
            $this->walk($p->default, $c);
        }
        foreach ($c->methods as $m) {
            if ($m->hookProp !== null) {
                if ($m->attrList !== null) {
                    $this->check($m->attrList, 4, $m, 0);
                }
                $this->walk($m->body, $c);
                continue;
            }
            $key = "m:$lc::" . strtolower($m->name);
            $this->record($m->attrList, $key, 4, $c, $m);
            $this->params($m->params, $key, $c);
            if (strtolower($m->name) === '__construct') {
                foreach ($m->params as $p) {
                    if ($p->promote) {
                        $this->record($p->attrList, "p:$lc::" . $p->name, 8, $c, $p, 32, false);
                    }
                }
            }
            $this->walk($m->body, $c);
        }
    }

    /** @param A\Param[] $params */
    private function params(array $params, string $fnKey, ?A\ClassDecl $cls): void
    {
        foreach ($params as $i => $p) {
            // (a promoted parameter is a property too: its attributes may target either)
            $this->record($p->attrList, "$fnKey#$i", 32, $cls, $p, $p->promote ? 8 : 0);
            $this->walk($p->default, $cls);
        }
    }

    /** $also: a target the declaration has as well (a promoted parameter); $check: run the compile-time checks */
    private function record(?A\AttrList $list, string $key, int $target, ?A\ClassDecl $cls, A\Node $at, int $also = 0,
        bool $check = true): void
    {
        if ($list === null) {
            return;
        }
        if ($check) {
            $this->check($list, $target, $at, $also);
        }
        if (!$this->lower) {
            return;
        }
        foreach ($list->all() as $a) {
            $thunk = $this->thunk($a, $cls);
            $this->table[$key][] = new A\ArrayLit([new A\ArrayItem(null, new A\StrLit($a->name)), new A\ArrayItem(null, $thunk),
                new A\ArrayItem(null, new A\IntLit($a->line))]);
        }
    }

    /** PHP's compile-time checks of the built-in attributes */
    private function check(A\AttrList $list, int $target, A\Node $at, int $also): void
    {
        $all = $list->all();
        $delayed = false;
        foreach ($all as $a) {
            $delayed = $delayed || strtolower($a->name) === 'delayedtargetvalidation';
        }
        $seen = [];
        foreach ($all as $a) {
            $lc = strtolower($a->name);
            foreach ($a->args as $arg) {
                if ($arg->unpack) {
                    throw $this->error('Cannot use unpacking in attribute argument list', $a, $at);
                }
            }
            if (!isset(self::INTERNAL[$lc])) {
                continue;
            }
            if (isset($seen[$lc])) {
                throw $this->error("Attribute \"{$a->name}\" must not be repeated", $a, $at);
            }
            $seen[$lc] = true;
            if ($delayed) {
                continue;
            }
            $flags = self::INTERNAL[$lc];
            if (!($flags & ($target | $also))) {
                throw $this->error("Attribute \"{$a->name}\" cannot target " . self::TARGET_NAMES[$target]
                    . ' (allowed targets: ' . self::targetList($flags) . ')', $a, $at);
            }
            if ($at instanceof A\ClassDecl) {
                $f = $at->flags;
                $kind = $f & A\ClassDecl::ENUM ? 'enum' : ($f & A\ClassDecl::INTERFACE ? 'interface'
                    : ($f & A\ClassDecl::TRAIT ? 'trait' : ($f & A\ClassDecl::ABSTRACT ? 'abstract class'
                    : ($f & A\ClassDecl::READONLY ? 'readonly class' : 'class'))));
                $bad = match ($lc) {
                    'attribute' => $kind !== 'class' && $kind !== 'readonly class',
                    'allowdynamicproperties' => in_array($kind, ['enum', 'interface', 'trait', 'readonly class'], true),
                    'deprecated' => $kind !== 'trait',
                    default => false,
                };
                if ($bad) {
                    $name = str_contains($at->name, '@anonymous') ? strstr($at->name, "\0", true) : $at->name;
                    throw $this->error("Cannot apply #[\\" . self::canonical($lc) . "] to $kind $name", null, $at);
                }
            }
            if ($lc === 'nodiscard' && ($at instanceof A\FunctionDecl || $at instanceof A\MethodDecl || $at instanceof A\Closure)) {
                if ($at instanceof A\MethodDecl && $at->hookProp !== null) {
                    throw $this->error('#[\\NoDiscard] is not supported for property hooks', null, $at);
                }
                $rt = strtolower(ltrim((string)$at->returnType, '\\'));
                if ($rt === 'void' || $rt === 'never') {
                    throw $this->error(($rt === 'void' ? 'A void function' : 'A never returning function')
                        . ' does not return a value, but #[\\NoDiscard] requires a return value', null, $at);
                }
            }
        }
    }

    private static function canonical(string $lc): string
    {
        return ['attribute' => 'Attribute', 'allowdynamicproperties' => 'AllowDynamicProperties', 'deprecated' => 'Deprecated'][$lc] ?? $lc;
    }

    /** the callable that evaluates the arguments of $a: [class, hidden static method] or a function name */
    private function thunk(A\Attribute $a, ?A\ClassDecl $cls): A\Expr
    {
        // __phpn_attr_N(): the arguments; __phpn_attr_N('Name'): new Name(arguments) (the call is on the attribute's line,
        // as PHP reports it)
        $items = [];
        foreach ($a->args as $arg) {
            $items[] = new A\ArrayItem($arg->name !== null ? new A\StrLit($arg->name) : null, $arg->value);
        }
        $newArgs = [];
        foreach ($a->args as $arg) {
            $newArgs[] = new A\Arg(clone $arg->value, false, $arg->name);
        }
        $p = new A\Variable('__phpn_new');
        $new = new A\New_(clone $p, $newArgs);
        $cond = new A\Ternary(new A\Binary('===', clone $p, new A\NullLit()), new A\ArrayLit($items), $new);
        foreach ([$p, $new, $cond, $cond->cond] as $n) {
            $n->line = $a->line;
        }
        $ret = new A\Return_($cond);
        $ret->line = $a->line;
        $params = [new A\Param('__phpn_new', new A\NullLit())];
        $name = '__phpn_attr_' . ++$this->n;
        if ($cls !== null && !($cls->flags & A\ClassDecl::INTERFACE)) {
            $m = new A\MethodDecl($name, $params, [$ret], A\Vis::PUBLIC, true, false, false);
            $m->line = $a->line;
            IncludeExpander::setFileIdx($m, $a->fileIdx);
            $cls->methods[] = $m;
            return new A\ArrayLit([new A\ArrayItem(null, new A\StrLit($cls->name)), new A\ArrayItem(null, new A\StrLit($name))]);
        }
        $f = new A\FunctionDecl($name, $params, [$ret]);
        $f->line = $a->line;
        IncludeExpander::setFileIdx($f, $a->fileIdx);
        $this->funcs[] = $f;
        return new A\StrLit($name);
    }

    public static function targetList(int $flags): string
    {
        $names = [];
        foreach (self::TARGET_NAMES as $bit => $n) {
            if ($flags & $bit) {
                $names[] = $n;
            }
        }
        return implode(', ', $names);
    }

    /** $a: the attribute the error is about (its line), null: the declaration's line */
    private function error(string $msg, ?A\Attribute $a, A\Node $at): CompileError
    {
        return new CompileError($msg, $this->files[$at->fileIdx] ?? '', $a?->line ?: $at->line);
    }
}
