<?php

declare(strict_types=1);

namespace Phpn\Compiler;

use Phpn\Ast as A;

/**
 * Type inference: determines which numeric type the local variables of a function have.
 *
 * Types (lattice):
 *   'b' — not known yet (⊥, only during analysis)
 *   'i' — always int and never overflows            -> C: int64_t
 *   'f' — always float                               -> C: double
 *   'n' — int or float (float if the int overflows)  -> C: Value, but its address is never taken (stays in a register)
 *   null — anything else (string, array, ...) or unsafe -> a regular Value
 *
 * 'i' only for expressions that cannot overflow: literals, (int), %, bitwise ops, strlen/count, functions
 * returning `int` and bounded loop variables (for ($i = A; $i < B; $i++), B is 'i'). Expressions like `$x + 1`
 * are 'n': in PHP an overflowing int becomes a float, and we keep the same semantics.
 *
 * Safety: references to the variable (&), global/static, unset, writing to it as an array/property, foreach,
 * catch, destructuring — make it untyped. If the scope contains try, yield, compact/extract/get_defined_vars/
 * func_get_args — the whole scope is not analyzed. For the remaining cases CodeGen has a safeguard: if the
 * address of a typed variable turns out to be needed, the function is regenerated without typing that variable.
 */
final class TypeInfer
{
    /** Builtins that always return int */
    private const INT_FUNCS = ['strlen' => 1, 'count' => 1, 'ord' => 1, 'mt_rand' => 1, 'rand' => 1, 'random_int' => 1,
        'intdiv' => 1, 'crc32' => 1, 'mb_strlen' => 1, 'mt_getrandmax' => 1, 'getrandmax' => 1, 'sizeof' => 1];
    /** Builtins that always return float */
    private const FLOAT_FUNCS = ['sqrt' => 1, 'sin' => 1, 'cos' => 1, 'tan' => 1, 'asin' => 1, 'acos' => 1, 'atan' => 1,
        'atan2' => 1, 'sinh' => 1, 'cosh' => 1, 'tanh' => 1, 'exp' => 1, 'log' => 1, 'log10' => 1, 'log2' => 1,
        'log1p' => 1, 'expm1' => 1, 'floor' => 1, 'ceil' => 1, 'round' => 1, 'fmod' => 1, 'pi' => 1, 'deg2rad' => 1,
        'rad2deg' => 1, 'hypot' => 1, 'fdiv' => 1, 'lcg_value' => 1];
    /** These functions read or modify variables in the scope by name */
    private const DYNAMIC_FUNCS = ['compact' => 1, 'extract' => 1, 'get_defined_vars' => 1, 'func_get_args' => 1,
        'func_get_arg' => 1, 'func_num_args' => 1, 'eval' => 1, 'parse_str' => 1];

    /** @var array<string, string|null> current type map */
    private array $kinds = [];

    /**
     * @param \Closure(A\Call): ?string $callKind return type of a user function ('i'/'f'/null)
     */
    public function __construct(private readonly \Closure $callKind) {}

    /**
     * @param A\Param[] $params
     * @param A\Stmt[] $body
     * @param array<string, true> $exclude these names are not typed (global, static, references, ones dropped in a previous attempt)
     * @return array<string, string> variable => 'i'|'f'|'n'
     */
    public function analyze(array $params, array $body, array $exclude): array
    {
        $this->kinds = [];
        $defs = [];     // name => [[kind, info], ...]
        $bad = $exclude;
        $abort = false;

        foreach ($params as $p) {
            $k = null;
            $t = $p->type === null ? '' : strtolower(ltrim($p->type, '\\'));
            if (!$p->byRef && !$p->variadic && !($p->default instanceof A\NullLit)) {
                $k = match ($t) {
                    'int' => 'i',
                    'float' => 'f',
                    default => null,
                };
                // the default value type must match: `float $x = 1` -> becomes float(1), `int $x = 1.5` is an error
                if ($k === 'i' && $p->default !== null && !($p->default instanceof A\IntLit)) {
                    $k = null;
                }
                if ($k === 'f' && $p->default !== null && !($p->default instanceof A\FloatLit || $p->default instanceof A\IntLit)) {
                    $k = null;
                }
            }
            if ($k === null) {
                $bad[$p->name] = true;
            } else {
                $defs[$p->name][] = ['param', $k];
            }
        }

        // 1) collect writes
        $walk = function (mixed $node) use (&$walk, &$defs, &$bad, &$abort): void {
            if (is_array($node)) {
                foreach ($node as $n) {
                    $walk($n);
                }
                return;
            }
            if (!$node instanceof A\Node || $node instanceof A\FunctionDecl || $node instanceof A\ClassDecl) {
                return;
            }
            if ($node instanceof A\Closure) {
                foreach ($node->uses as $u) {
                    if ($u->byRef) {
                        $bad[$u->name] = true;
                    }
                }
                return; // its body is a separate scope (arrow fn captures by value)
            }
            if ($node instanceof A\Try_ || $node instanceof A\Yield_ || $node instanceof A\YieldFrom || $node instanceof A\IncludeBlock
                || $node instanceof A\Goto_ || $node instanceof A\Label || $node instanceof A\VarVar
                || $node instanceof A\DynInclude || $node instanceof A\DynEval) {
                $abort = true;
                return;
            }
            if ($node instanceof A\Call && (isset(self::DYNAMIC_FUNCS[strtolower(ltrim($node->name, '\\'))])
                || isset(self::DYNAMIC_FUNCS[strtolower((string)$node->fallback)]))) {
                $abort = true;
                return;
            }
            if ($node instanceof A\Assign) {
                $t = $node->target;
                if ($t instanceof A\Variable) {
                    if ($node->op === null) {
                        $defs[$t->name][] = ['expr', $node->value];
                    } elseif (in_array($node->op, ['+', '-', '*', '/', '%', '**', '&', '|', '^', '<<', '>>'], true)) {
                        $defs[$t->name][] = ['op', $node];
                    } else {
                        $bad[$t->name] = true; // .= ??=
                    }
                } else {
                    $this->markWriteBase($t, $bad);
                }
            } elseif ($node instanceof A\IncDec) {
                if ($node->target instanceof A\Variable) {
                    $defs[$node->target->name][] = ['inc', $node];
                } else {
                    $this->markWriteBase($node->target, $bad);
                }
            } elseif ($node instanceof A\AssignRef) {
                $this->markWriteBase($node->target, $bad);
                $this->markWriteBase($node->source, $bad);
            } elseif ($node instanceof A\Foreach_) {
                $this->markWriteBase($node->valueVar, $bad);
                if ($node->keyVar !== null) {
                    $this->markWriteBase($node->keyVar, $bad);
                }
            } elseif ($node instanceof A\Unset_) {
                foreach ($node->targets as $t) {
                    $this->markWriteBase($t, $bad);
                }
            } elseif ($node instanceof A\Global_) {
                foreach ($node->names as $n) {
                    $bad[$n] = true;
                }
            } elseif ($node instanceof A\StaticVar) {
                foreach ($node->vars as [$n, $_]) {
                    $bad[$n] = true;
                }
            } elseif ($node instanceof A\CatchClause && $node->var !== null) {
                $bad[$node->var] = true;
            }
            foreach (get_object_vars($node) as $k => $v) {
                if ($k !== 'line' && (is_array($v) || $v instanceof A\Node)) {
                    $walk($v);
                }
            }
        };
        $walk($body);
        if ($abort) {
            return [];
        }

        // 2) bounded loop variables: for ($i = A; $i < B; $i++)
        $bounded = []; // spl_object_id(step expression) => bound expression
        $this->findBounded($body, $bounded);

        // 3) fixed point
        foreach ($defs as $name => $_) {
            if (!isset($bad[$name])) {
                $this->kinds[$name] = 'b';
            }
        }
        for ($iter = 0; $iter < 50; $iter++) {
            $changed = false;
            foreach ($defs as $name => $list) {
                if (!isset($this->kinds[$name])) {
                    continue;
                }
                $k = 'b';
                foreach ($list as [$what, $info]) {
                    $dk = match ($what) {
                        'param' => $info,
                        'expr' => $this->typeOf($info),
                        'op' => $this->typeOf(new A\Binary($info->op, $info->target, $info->value)),
                        'inc' => $this->incKind($name, $info, $bounded),
                    };
                    if ($what === 'op' && isset($bounded[spl_object_id($info)])) {
                        $dk = $this->typeOf($bounded[spl_object_id($info)]) === 'i' ? 'i' : $dk;
                    }
                    $k = self::join($k, $dk);
                    if ($k === null) {
                        break;
                    }
                }
                if ($k !== $this->kinds[$name]) {
                    $changed = true;
                    if ($k === null) {
                        unset($this->kinds[$name]);
                    } else {
                        $this->kinds[$name] = $k;
                    }
                }
            }
            if (!$changed) {
                break;
            }
        }

        // 4) definite initialization: a value must be assigned before any read
        $paramNames = array_flip(array_map(fn (A\Param $p) => $p->name, $params));
        $out = [];
        foreach ($this->kinds as $name => $k) {
            if ($k === 'b') {
                continue;
            }
            if (!isset($paramNames[$name]) && !$this->definitelyInit($body, $name)) {
                continue;
            }
            $out[$name] = $k;
        }
        $this->kinds = $out;
        return $out;
    }

    private function markWriteBase(A\Expr $e, array &$bad): void
    {
        while ($e instanceof A\Index || $e instanceof A\PropFetch) {
            $e = $e instanceof A\Index ? $e->base : $e->obj;
        }
        if ($e instanceof A\Variable) {
            $bad[$e->name] = true;
        } elseif ($e instanceof A\ArrayLit) {
            foreach ($e->items as $it) {
                if ($it !== null) {
                    $this->markWriteBase($it->value, $bad);
                }
            }
        }
    }

    private function incKind(string $name, A\IncDec $e, array $bounded): ?string
    {
        $k = $this->kinds[$name] ?? null;
        if (isset($bounded[spl_object_id($e)])) {
            return $this->typeOf($bounded[spl_object_id($e)]) === 'i' ? 'i' : ($k === 'b' ? 'b' : 'n');
        }
        return match ($k) {
            'b' => 'b',
            'i', 'n' => 'n',
            'f' => 'f',
            default => null,
        };
    }

    /** for ($i = A; $i < B; $i++) — if $i is not written anywhere else, $i++ cannot overflow */
    private function findBounded(mixed $node, array &$bounded): void
    {
        if (is_array($node)) {
            foreach ($node as $n) {
                $this->findBounded($n, $bounded);
            }
            return;
        }
        if (!$node instanceof A\Node || $node instanceof A\FunctionDecl || $node instanceof A\ClassDecl || $node instanceof A\Closure) {
            return;
        }
        if ($node instanceof A\For_ && count($node->init) === 1 && count($node->cond) === 1 && count($node->step) === 1) {
            $init = $node->init[0];
            $cond = $node->cond[0];
            $step = $node->step[0];
            if ($init instanceof A\Assign && $init->op === null && $init->target instanceof A\Variable
                && $cond instanceof A\Binary && $cond->left instanceof A\Variable && $cond->left->name === $init->target->name) {
                $v = $init->target->name;
                $dir = self::stepDir($step, $v);
                $ok = match ($cond->op) {
                    '<' => $dir === 1,
                    '<=' => $dir === 1 && $cond->right instanceof A\IntLit && $cond->right->value < PHP_INT_MAX,
                    '>' => $dir === -1,
                    '>=' => $dir === -1 && $cond->right instanceof A\IntLit && $cond->right->value > PHP_INT_MIN,
                    default => false,
                };
                if ($ok && !self::mentions($cond->right, $v) && self::writeCount($node->body, $v) === 0) {
                    $bounded[spl_object_id($step)] = $cond->right;
                }
            }
        }
        foreach (get_object_vars($node) as $k => $v) {
            if ($k !== 'line' && (is_array($v) || $v instanceof A\Node)) {
                $this->findBounded($v, $bounded);
            }
        }
    }

    private static function stepDir(A\Expr $s, string $v): int
    {
        if ($s instanceof A\IncDec && $s->target instanceof A\Variable && $s->target->name === $v) {
            return $s->inc ? 1 : -1;
        }
        if ($s instanceof A\Assign && $s->target instanceof A\Variable && $s->target->name === $v
            && $s->value instanceof A\IntLit && $s->value->value === 1 && in_array($s->op, ['+', '-'], true)) {
            return $s->op === '+' ? 1 : -1;
        }
        return 0;
    }

    /** Number of writes to the variable in the body (excluding nested functions/closures) */
    private static function writeCount(mixed $node, string $v): int
    {
        if (is_array($node)) {
            return array_sum(array_map(fn ($n) => self::writeCount($n, $v), $node));
        }
        if (!$node instanceof A\Node || $node instanceof A\FunctionDecl || $node instanceof A\ClassDecl || $node instanceof A\Closure) {
            return 0;
        }
        $n = 0;
        if (($node instanceof A\Assign || $node instanceof A\IncDec) && $node->target instanceof A\Variable && $node->target->name === $v) {
            $n++;
        }
        foreach (get_object_vars($node) as $k => $c) {
            if ($k !== 'line' && (is_array($c) || $c instanceof A\Node)) {
                $n += self::writeCount($c, $v);
            }
        }
        return $n;
    }

    /** Does the expression (or statement) mention the variable (arrow fn bodies and closure use lists count too) */
    public static function mentions(mixed $node, string $v): bool
    {
        if (is_array($node)) {
            foreach ($node as $n) {
                if (self::mentions($n, $v)) {
                    return true;
                }
            }
            return false;
        }
        if (!$node instanceof A\Node || $node instanceof A\FunctionDecl || $node instanceof A\ClassDecl) {
            return false;
        }
        if ($node instanceof A\Variable) {
            return $node->name === $v;
        }
        if ($node instanceof A\Closure && !$node->isArrow) {
            foreach ($node->uses as $u) {
                if ($u->name === $v) {
                    return true;
                }
            }
            return false;
        }
        foreach (get_object_vars($node) as $k => $c) {
            if ($k !== 'line' && (is_array($c) || $c instanceof A\Node) && self::mentions($c, $v)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Whether the variable gets a value before it is read in the statement list.
     * Rule: the first statement mentioning the variable is `$v = expr;` (expr does not mention $v) or a for
     * starting like that; or, if all mentions are inside one compound statement — the same rule applies to
     * each of its inner blocks (the conditions must not contain $v).
     */
    private function definitelyInit(array $stmts, string $v): bool
    {
        $first = null;
        foreach ($stmts as $i => $s) {
            if (self::mentions($s, $v)) {
                $first = $i;
                break;
            }
        }
        if ($first === null) {
            return true;
        }
        $s = $stmts[$first];
        if ($s instanceof A\ExprStmt && self::isInitAssign($s->expr, $v)) {
            return true;
        }
        if ($s instanceof A\For_ && $s->init !== [] && self::isInitAssign($s->init[0], $v)) {
            return true;
        }
        for ($j = $first + 1; $j < count($stmts); $j++) {
            if (self::mentions($stmts[$j], $v)) {
                return false;
            }
        }
        $blocks = match (true) {
            $s instanceof A\Block => self::mentions([], $v) ? null : [$s->stmts],
            $s instanceof A\If_ => self::mentions($s->cond, $v) || array_filter($s->elseifs, fn ($e) => self::mentions($e[0], $v))
                ? null
                : array_merge([$s->then], array_map(fn ($e) => $e[1], $s->elseifs), $s->else !== null ? [$s->else] : []),
            $s instanceof A\While_ => self::mentions($s->cond, $v) ? null : [$s->body],
            $s instanceof A\For_ => self::mentions([$s->init, $s->cond, $s->step], $v) ? null : [$s->body],
            $s instanceof A\Foreach_ => self::mentions([$s->subject, $s->keyVar, $s->valueVar], $v) ? null : [$s->body],
            default => null,
        };
        if ($blocks === null) {
            return false;
        }
        foreach ($blocks as $b) {
            if (!$this->definitelyInit($b, $v)) {
                return false;
            }
        }
        return true;
    }

    private static function isInitAssign(A\Expr $e, string $v): bool
    {
        return $e instanceof A\Assign && $e->op === null && $e->target instanceof A\Variable && $e->target->name === $v
            && !self::mentions($e->value, $v);
    }

    private static function join(?string $a, ?string $b): ?string
    {
        if ($a === null || $b === null) {
            return null;
        }
        if ($a === 'b') {
            return $b;
        }
        if ($b === 'b' || $a === $b) {
            return $a;
        }
        return 'n';
    }

    /** Expression type given the computed types (CodeGen uses this function too) */
    public function typeOf(A\Expr $e): ?string
    {
        switch (true) {
            case $e instanceof A\IntLit:
                return 'i';
            case $e instanceof A\FloatLit:
                return 'f';
            case $e instanceof A\Variable:
                return $this->kinds[$e->name] ?? null;
            case $e instanceof A\Cast:
                return match ($e->type) {
                    'int' => 'i',
                    'float' => 'f',
                    default => null,
                };
            case $e instanceof A\Unary:
                $k = $this->typeOf($e->expr);
                return match ($e->op) {
                    '-' => match ($k) {
                        'i', 'n' => 'n',
                        default => $k,
                    },
                    '+' => $k,
                    '~' => $k === 'i' || $k === 'b' ? $k : null,
                    default => null,
                };
            case $e instanceof A\Binary:
                return self::arith($e->op, $this->typeOf($e->left), $this->typeOf($e->right));
            case $e instanceof A\Ternary:
                if ($e->then === null) {
                    return null;
                }
                return self::join($this->typeOf($e->then), $this->typeOf($e->else));
            case $e instanceof A\Assign:
                if ($e->target instanceof A\Variable && ($e->op === null || in_array($e->op, ['+', '-', '*', '/', '%', '**', '&', '|', '^', '<<', '>>'], true))) {
                    return $this->kinds[$e->target->name] ?? null;
                }
                return null;
            case $e instanceof A\IncDec:
                return $e->target instanceof A\Variable ? ($this->kinds[$e->target->name] ?? null) : null;
            case $e instanceof A\Call:
                return $this->callType($e);
        }
        return null;
    }

    private function callType(A\Call $e): ?string
    {
        foreach ($e->args as $a) {
            if ($a->unpack || $a->name !== null) {
                return null;
            }
        }
        $user = ($this->callKind)($e);
        if ($user !== false) {
            return $user; // user function: 'i' / 'f' / null
        }
        $name = strtolower(ltrim($e->fallback ?? $e->name, '\\'));
        if (isset(self::INT_FUNCS[$name])) {
            return 'i';
        }
        if (isset(self::FLOAT_FUNCS[$name])) {
            return 'f';
        }
        if ($name === 'abs' && count($e->args) === 1) {
            return match ($this->typeOf($e->args[0]->value)) {
                'i', 'n' => 'n',
                'f' => 'f',
                'b' => 'b',
                default => null,
            };
        }
        return null;
    }

    public static function arith(string $op, ?string $a, ?string $b): ?string
    {
        if ($a === null || $b === null) {
            return null;
        }
        if ($a === 'b' || $b === 'b') {
            return 'b';
        }
        return match ($op) {
            '+', '-', '*', '/', '**' => $a === 'f' || $b === 'f' ? 'f' : 'n',
            '%', '&', '|', '^', '<<', '>>' => $a === 'i' && $b === 'i' ? 'i' : null,
            default => null,
        };
    }

    /** @param array<string, string> $kinds */
    public function setKinds(array $kinds): void
    {
        $this->kinds = $kinds;
    }
}
