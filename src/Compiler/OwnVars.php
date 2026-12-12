<?php

declare(strict_types=1);

namespace Phpn\Compiler;

use Phpn\Ast as A;
use Phpn\CompileError;

/**
 * Owning variables: a fast path for __destruct (runtime/gc.c, "owning variables").
 *
 * PHP runs a destructor when the last reference to the object goes away; phpn has no reference counts, so a dropped
 * object with __destruct is a candidate that a check at the next statement looks for (a search of the stack and the
 * heap, else a collection). That costs microseconds per drop. Most objects with __destruct live in one variable
 * though: `$lock = new Lock(...)`, used as `$lock->prop` and `$lock->method()`, then overwritten, unset or left at the
 * function's return. For such a variable the compiler proves that no copy of the object is ever made:
 *
 * - every occurrence of the variable is `$x = <expr>;` (as a statement), unset($x), `$x->prop` (read or written),
 *   `$x->method(...)`, isset()/empty() of it, `$x instanceof C`, `$x === <expr>` / `!==`;
 * - the methods called on it and the constructor do not let $this go ("this-safe": $this only as `$this->prop`, as the
 *   object of calls of this-safe methods, of parent::/self:: calls; no closure that binds $this, no debug_backtrace());
 * - the class (and its parents) is the program's, with __destruct, no magic __get/__set/__isset/__unset, no hooks;
 * - nothing else reaches the variable: no reference to it (&), no global/static, no closure capturing it, no $$name,
 *   compact(), extract(), get_defined_vars(), no generator, no include/eval known only at run time; a variable of the
 *   main scope also must not be named by `global` or reached through $GLOBALS anywhere in the program.
 *
 * Such a variable gets a flag (`ow_x`): set when `$x = new C(...)` (C eligible) stores a fresh object in it, cleared
 * by any other assignment. While it is set, the variable holds the only reference: overwriting the variable, unset()
 * and the function's return destruct the object at once (phpn_own_release()), with no check. The return releases
 * them in PHP's order (the order of the function's variables): only while every variable before them holds no
 * array, object or closure (else that variable may be destructed first, by a check after the return: the owned
 * objects after it then wait for that check as well).
 */
trait OwnVars
{
    /** the program's: names in `global` statements ('*': $GLOBALS is used), and whether code is loaded at run time */
    private ?array $ownGlobalNames = null;
    /** "Class::methodnode" => this-safe (null while it is being decided) */
    private array $ownThisSafe = [];

    /**
     * Before a function body is generated (after its variables are bound): decides its owning variables and
     * declares their flags. $main: the main scope.
     * @param A\Param[] $params
     */
    private function ownBegin(array $params, array $body, bool $main = false): void
    {
        $this->scope->owned = [];
        if (!$this->programHasDestructor() || $this->scope->isGenerator) {
            return;
        }
        if ($main && ($this->units || ($this->ownGlobalNames['*'] ?? false))) {
            return;
        }
        $st = ['new' => [], 'anew' => [], 'ainit' => [], 'bad' => [], 'calls' => [], 'acalls' => [], 'objuse' => [], 'arruse' => [],
            'poison' => false, 'try' => false];
        $this->ownScan($body, $st, false);
        if ($st['poison']) {
            return;
        }
        $this->scope->ownedArr = [];
        foreach (array_keys($st['new'] + $st['anew']) as $name) {
            $v = $this->scope->vars[$name] ?? null;
            if (isset($st['bad'][$name]) || $v === null || isset($this->scope->kinds[$name]) || ($v['boxed'] ?? false)
                || ($v['rebind'] ?? false) || isset($v['static']) || str_starts_with((string)$v['lv'], 's_')
                || (!$main && !($v['local'] ?? false)) || ($main && isset($this->ownGlobalNames[$name]))
                || $name === 'this' || $name === 'GLOBALS' || !preg_match('/^[gv]_\w+$/', (string)$v['lv'])) {
                continue;
            }
            // an object variable ($x = new C) or an array of such objects ($a = []; $a[k] = new C)
            $arr = isset($st['anew'][$name]);
            if ($arr ? isset($st['new'][$name]) || isset($st['objuse'][$name]) || !isset($st['ainit'][$name]) : isset($st['arruse'][$name])) {
                continue;
            }
            foreach ($st[$arr ? 'anew' : 'new'][$name] as $c) {
                foreach (array_keys($st[$arr ? 'acalls' : 'calls'][$name] ?? []) as $lc) {
                    $m = $c->methods[$lc] ?? null;
                    if ($m === null || (!$m['static'] && !$this->ownThisSafe($c, $m))) {
                        continue 3;
                    }
                }
            }
            $this->scope->owned[$name] = 'ow_' . substr((string)$v['lv'], 2);
            if ($arr) {
                $this->scope->ownedArr[$name] = true;
            }
        }
        if (!$this->scope->owned) {
            return;
        }
        // (a local flag in a function with try lives in memory: longjmp; the main scope's are static)
        $decl = $main ? 'static int' : ($st['try'] ? 'volatile int' : 'int');
        foreach ($this->scope->owned as $f) {
            $this->emit("$decl $f = 0;");
        }
    }

    /** `$x = new C(...)`: C is a class whose fresh object an owning variable may hold */
    private function ownEligibleNew(A\Expr $e): ?ClassInfo
    {
        if (!$e instanceof A\New_ || !is_string($e->class) || $e->anonClass !== null) {
            return null;
        }
        $lc = strtolower(ltrim($e->class, '\\'));
        if ($lc === 'static') {
            return null;
        }
        if (!isset($this->classes[$lc]) && !in_array($lc, ['self', 'parent'], true)) {
            return null;
        }
        try {
            $c = $this->resolveClassName($e->class, $e);
        } catch (CompileError) {
            return null;
        }
        if ($c === null || !$this->ownClassOk($c)) {
            return null;
        }
        $ctor = $c->methods['__construct'] ?? null;
        if ($ctor !== null && (!ClassInfo::canAccess($ctor['vis'], $ctor['decl'], $this->scope->cls) || !$this->ownThisSafe($c, $ctor))) {
            return null;
        }
        return $c;
    }

    private function ownClassOk(ClassInfo $c): bool
    {
        $d = $c->methods['__destruct'] ?? null;
        if ($d === null || $d['abstract'] || $c->isAbstract() || $c->isInterface()
            || ($c->decl->flags & (A\ClassDecl::ENUM | A\ClassDecl::TRAIT))) {
            return false;
        }
        for ($p = $c; $p !== null; $p = $p->parent) {
            if ($p->decl->isPrelude || $this->ownLibNode($p->decl)) {
                return false;
            }
        }
        foreach (['__get', '__set', '__isset', '__unset', '__call'] as $magic) {
            if (isset($c->methods[$magic])) {
                return false;
            }
        }
        foreach ($c->props as $p) {
            if (!empty($p['hooks'])) {
                return false;
            }
        }
        return true;
    }

    private function ownLibNode(A\Node $n): bool
    {
        return str_starts_with((string)($this->files[$n->fileIdx] ?? ''), dirname(__DIR__, 2) . '/lib/');
    }

    /** the scan of a body for ownBegin() ($stmt: $n is the expression of a statement, its value is not used) */
    private function ownScan(mixed $n, array &$st, bool $stmt): void
    {
        if (is_array($n)) {
            foreach ($n as $x) {
                $this->ownScan($x, $st, false);
            }
            return;
        }
        if (!$n instanceof A\Node || $n instanceof A\FunctionDecl || $n instanceof A\ClassDecl) {
            return;
        }
        $isVar = fn ($e) => $e instanceof A\Variable && $e->name !== 'this';
        $isElem = fn ($e) => $e instanceof A\Index && $isVar($e->base);
        switch (true) {
            case $n instanceof A\ExprStmt:
                $this->ownScan($n->expr, $st, true);
                return;
            case $n instanceof A\For_:
                foreach (array_merge($n->init, $n->step) as $e) {
                    $this->ownScan($e, $st, true);
                }
                $this->ownScan($n->cond, $st, false);
                $this->ownScan($n->body, $st, false);
                return;
            case $n instanceof A\Assign && $n->op === null && $isVar($n->target):
                $name = $n->target->name;
                if ($n->value instanceof A\New_) {
                    if (!$stmt) {
                        $st['bad'][$name] = true;
                    } elseif (($c = $this->ownEligibleNew($n->value)) !== null) {
                        $st['new'][$name][$c->lc()] = $c;
                    }
                } elseif ($stmt && $n->value instanceof A\ArrayLit && !$n->value->items) {
                    $st['ainit'][$name] = true;
                }
                $this->ownScan($n->value, $st, false);
                return;
            case $n instanceof A\Assign && $n->op === null && $isElem($n->target):
                // $a[k] = <expr> / $a[] = <expr>
                $name = $n->target->base->name;
                $st['arruse'][$name] = true;
                if (!$stmt) {
                    $st['bad'][$name] = true;
                } elseif (($c = $this->ownEligibleNew($n->value)) !== null) {
                    $st['anew'][$name][$c->lc()] = $c;
                }
                $this->ownScan([$n->target->key, $n->value], $st, false);
                return;
            case $n instanceof A\Unset_:
                foreach ($n->targets as $t) {
                    if ($isElem($t) && $t->key !== null) {
                        $st['arruse'][$t->base->name] = true;
                        $this->ownScan($t->key, $st, false);
                    } elseif (!$isVar($t)) {
                        $this->ownScan($t, $st, false);
                    }
                }
                return;
            case $n instanceof A\PropFetch:
                if ($isVar($n->obj)) {
                    $st['objuse'][$n->obj->name] = true;
                } elseif ($isElem($n->obj) && $n->obj->key !== null) {
                    $st['arruse'][$n->obj->base->name] = true;
                    $this->ownScan($n->obj->key, $st, false);
                } else {
                    $this->ownScan($n->obj, $st, false);
                }
                $this->ownScan($n->name, $st, false);
                return;
            case $n instanceof A\MethodCall:
                if ($isVar($n->obj) && is_string($n->name)) {
                    $st['objuse'][$n->obj->name] = true;
                    $st['calls'][$n->obj->name][strtolower($n->name)] = true;
                } elseif ($isElem($n->obj) && $n->obj->key !== null && is_string($n->name)) {
                    $st['arruse'][$n->obj->base->name] = true;
                    $st['acalls'][$n->obj->base->name][strtolower($n->name)] = true;
                    $this->ownScan($n->obj->key, $st, false);
                } else {
                    $this->ownScan($n->obj, $st, false);
                    $this->ownScan($n->name, $st, false);
                }
                $this->ownScan($n->args, $st, false);
                return;
            case $n instanceof A\Isset_:
                foreach ($n->vars as $v) {
                    if ($isElem($v) && $v->key !== null) {
                        $st['arruse'][$v->base->name] = true;
                        $this->ownScan($v->key, $st, false);
                    } elseif (!$isVar($v)) {
                        $this->ownScan($v, $st, false);
                    }
                }
                return;
            case $n instanceof A\Empty_ && $isVar($n->expr):
                return;
            case $n instanceof A\Empty_ && $isElem($n->expr) && $n->expr->key !== null:
                $st['arruse'][$n->expr->base->name] = true;
                $this->ownScan($n->expr->key, $st, false);
                return;
            case $n instanceof A\Instanceof_:
                if ($isVar($n->expr)) {
                    $st['objuse'][$n->expr->name] = true;
                } else {
                    $this->ownScan($n->expr, $st, false);
                }
                $this->ownScan($n->class, $st, false);
                return;
            case $n instanceof A\Binary && ($n->op === '===' || $n->op === '!=='):
                foreach ([$n->left, $n->right] as $side) {
                    if ($isVar($side)) {
                        $st['objuse'][$side->name] = true;
                    } else {
                        $this->ownScan($side, $st, false);
                    }
                }
                return;
            case $n instanceof A\Call && count($n->args) === 1 && $isVar($n->args[0]->value) && !$n->args[0]->unpack && $n->args[0]->name === null
                && in_array(strtolower(ltrim($n->fallback ?? $n->name, '\\')), ['count', 'sizeof', 'array_key_first', 'array_key_last', 'array_keys'], true):
                // (these read the array, they keep none of its elements)
                $st['arruse'][$n->args[0]->value->name] = true;
                return;
            case $n instanceof A\Variable:
                $st['bad'][$n->name] = true;
                return;
            case $n instanceof A\FirstClassCallable && $n->call instanceof A\MethodCall && $isVar($n->call->obj):
                $st['bad'][$n->call->obj->name] = true; // the closure is bound to the object
                $this->ownScan($n->call->args, $st, false);
                return;
            case $n instanceof A\Closure:
                if ($n->isArrow) {
                    // an arrow function captures by value every variable of the scope it uses
                    $this->ownArrowVars($n, $st);
                } else {
                    foreach ($n->uses as $u) {
                        $st['bad'][$u->name] = true;
                    }
                }
                return;
            case $n instanceof A\Global_:
                foreach ($n->names as $name) {
                    $st['bad'][$name] = true;
                }
                return;
            case $n instanceof A\StaticVar:
                foreach ($n->vars as [$name]) {
                    $st['bad'][$name] = true;
                }
                $this->ownScan(array_map(fn ($v) => $v[1], $n->vars), $st, false);
                return;
            case $n instanceof A\CatchClause:
                if ($n->var !== null) {
                    $st['bad'][$n->var] = true;
                }
                $this->ownScan($n->body, $st, false);
                return;
            case $n instanceof A\Try_:
                $st['try'] = true;
                break;
            case $n instanceof A\VarVar || $n instanceof A\DynInclude || $n instanceof A\DynEval || $n instanceof A\Include_
                || $n instanceof A\IncludeUnit || $n instanceof A\Yield_ || $n instanceof A\YieldFrom:
                $st['poison'] = true;
                return;
            case $n instanceof A\Call:
                $lc = strtolower(ltrim($n->fallback ?? $n->name, '\\'));
                if (in_array($lc, ['compact', 'extract', 'get_defined_vars', 'func_get_args', 'func_get_arg', 'debug_backtrace', 'parse_str'], true)) {
                    $st['poison'] = true;
                    return;
                }
                break;
        }
        foreach (get_object_vars($n) as $k => $v) {
            if ($k !== 'line' && $k !== 'fileIdx' && (is_array($v) || $v instanceof A\Node)) {
                $this->ownScan($v, $st, false);
            }
        }
    }

    /** the variables an arrow function uses (it and the arrow functions in it capture them) */
    private function ownArrowVars(mixed $n, array &$st): void
    {
        if (is_array($n)) {
            foreach ($n as $x) {
                $this->ownArrowVars($x, $st);
            }
            return;
        }
        if (!$n instanceof A\Node || $n instanceof A\FunctionDecl || $n instanceof A\ClassDecl) {
            return;
        }
        if ($n instanceof A\Variable) {
            $st['bad'][$n->name] = true;
            return;
        }
        if ($n instanceof A\VarVar) {
            $st['poison'] = true;
        }
        if ($n instanceof A\Closure && !$n->isArrow) {
            foreach ($n->uses as $u) {
                $st['bad'][$u->name] = true;
            }
            return;
        }
        foreach (get_object_vars($n) as $k => $v) {
            if ($k !== 'line' && $k !== 'fileIdx' && (is_array($v) || $v instanceof A\Node)) {
                $this->ownArrowVars($v, $st);
            }
        }
    }

    /**
     * Method $m called on an object of class $c: whether it lets $this go (stores it, returns it, passes it, binds it
     * to a closure). $this only as `$this->prop` and as the object of calls of this-safe methods.
     */
    private function ownThisSafe(ClassInfo $c, array $m): bool
    {
        if ($m['static']) {
            return true;
        }
        $node = $m['node'];
        $key = $c->lc() . '::' . spl_object_id($node);
        if (array_key_exists($key, $this->ownThisSafe)) {
            return $this->ownThisSafe[$key] ?? false; // (recursion: not known yet)
        }
        if ($m['abstract'] || $node->body === null || $node->hookProp !== null || $this->ownLibNode($node)) {
            return $this->ownThisSafe[$key] = false;
        }
        $this->ownThisSafe[$key] = null;
        $ok = $this->ownThisScan($node->body, $c, $m['decl']);
        if (!$ok) {
            // what was decided while this one was assumed safe may be wrong: decide it again
            foreach ($this->ownThisSafe as $k => $v) {
                if ($v === true) {
                    unset($this->ownThisSafe[$k]);
                }
            }
        }
        return $this->ownThisSafe[$key] = $ok;
    }

    private function ownThisScan(mixed $n, ClassInfo $c, ClassInfo $decl): bool
    {
        if (is_array($n)) {
            foreach ($n as $x) {
                if (!$this->ownThisScan($x, $c, $decl)) {
                    return false;
                }
            }
            return true;
        }
        if (!$n instanceof A\Node || $n instanceof A\FunctionDecl || $n instanceof A\ClassDecl) {
            return true;
        }
        $isThis = fn ($e) => $e instanceof A\Variable && $e->name === 'this';
        switch (true) {
            case $n instanceof A\Variable:
                return $n->name !== 'this';
            case $n instanceof A\PropFetch && $isThis($n->obj):
                return $this->ownThisScan($n->name, $c, $decl);
            case $n instanceof A\MethodCall && $isThis($n->obj):
                if (!is_string($n->name)) {
                    return false;
                }
                $t = $c->methods[strtolower($n->name)] ?? null;
                return $t !== null && $this->ownThisSafe($c, $t) && $this->ownThisScan($n->args, $c, $decl);
            case $n instanceof A\StaticCall:
                if (!is_string($n->class)) {
                    return false;
                }
                $lc = strtolower(ltrim($n->class, '\\'));
                $d = match ($lc) {
                    'parent' => $decl->parent,
                    'self' => $decl,
                    'static' => $c,
                    default => $this->classes[$lc] ?? null,
                };
                $t = $d?->methods[strtolower($n->name)] ?? null;
                if ($t === null) {
                    return false;
                }
                if (!$t['static'] && !($c->isSubclassOf($d) && $this->ownThisSafe($c, $t))) {
                    return false;
                }
                return $this->ownThisScan($n->args, $c, $decl);
            case $n instanceof A\New_:
                return $this->ownThisScan($n->args, $c, $decl) && (!$n->class instanceof A\Expr || $this->ownThisScan($n->class, $c, $decl));
            case $n instanceof A\Closure:
                return $n->isStatic; // a closure binds $this
            case $n instanceof A\VarVar || $n instanceof A\DynInclude || $n instanceof A\DynEval || $n instanceof A\Include_
                || $n instanceof A\IncludeBlock || $n instanceof A\Yield_ || $n instanceof A\YieldFrom:
                return false;
            case $n instanceof A\Call:
                $lc = strtolower(ltrim($n->fallback ?? $n->name, '\\'));
                if (in_array($lc, ['debug_backtrace', 'debug_print_backtrace', 'get_defined_vars', 'compact', 'extract', 'func_get_args', 'func_get_arg'], true)) {
                    return false;
                }
                break;
        }
        foreach (get_object_vars($n) as $k => $v) {
            if ($k !== 'line' && $k !== 'fileIdx' && (is_array($v) || $v instanceof A\Node) && !$this->ownThisScan($v, $c, $decl)) {
                return false;
            }
        }
        return true;
    }

    /** `$x = <expr>` of an owning variable */
    private function ownAssign(string $name, A\Expr $value): string
    {
        $f = $this->scope->owned[$name];
        $p = $this->var($name, 'ptr');
        $t = $this->tmp();
        $v = $this->copyExpr($value);
        if (isset($this->scope->ownedArr[$name])) {
            // an array of owned objects: `$a = []` starts one, anything else ends it (the old one's objects go)
            $flag = $value instanceof A\ArrayLit && !$value->items ? 1 : 0;
            return "({ Value $t = $v; int {$t}o = $f; $f = $flag; {$t}o ? phpn_own_assign_arr($p, $t) : phpn_assign($p, $t); })";
        }
        $flag = $this->ownEligibleNew($value) !== null ? 1 : 0;
        $v = $this->ownNewCall($v, $flag === 1);
        return "({ Value $t = $v; int {$t}o = $f; $f = $flag; {$t}o ? phpn_own_assign($p, $t) : phpn_assign($p, $t); })";
    }

    /** the object's own phpn_new() in the code of `new C(...)` (before its arguments): the constructor's return cannot drop it */
    private function ownNewCall(string $v, bool $owned): string
    {
        $i = strpos($v, '= phpn_new(');
        $j = strpos($v, '({', 2);
        if ($owned && str_starts_with($v, '({ ') && $i !== false && ($j === false || $i < $j)) {
            $v = substr_replace($v, '= phpn_new_own(', $i, strlen('= phpn_new('));
        }
        return $v;
    }

    /** `$a[k] = <expr>` / `$a[] = <expr>` of an owning array variable */
    private function ownDimAssign(A\Index $target, A\Expr $value): string
    {
        $f = $this->scope->owned[$target->base->name];
        $p = $this->var($target->base->name, 'ptr');
        $t = $this->tmp();
        $eligible = $this->ownEligibleNew($value) !== null;
        $v = $this->ownNewCall($this->copyExpr($value), $eligible);
        $plain = $this->assignTo($target, $t);
        if (!$eligible) {
            // anything else in it: the array is no longer only owned objects
            return "({ Value $t = $v; $f = 0; $plain; })";
        }
        $own = $target->key === null ? "phpn_own_dim_append($p, $t)" : "phpn_own_dim_set($p, " . $this->expr($target->key) . ", $t)";
        return "({ Value $t = $v; $f ? $own : $plain; })";
    }

    /** unset($a[k]) of an owning array variable */
    private function ownUnsetDim(A\Index $t): string
    {
        $f = $this->scope->owned[$t->base->name];
        $p = $this->var($t->base->name, 'ptr');
        $k = $this->tmp();
        return "{ Value $k = " . $this->expr($t->key) . "; if ($f) phpn_own_unset_dim($p, $k); else phpn_unset_dim($p, $k); }";
    }

    /** unset($x) of an owning variable */
    private function ownUnset(string $name): string
    {
        $f = $this->scope->owned[$name];
        $p = $this->var($name, 'ptr');
        $fn = isset($this->scope->ownedArr[$name]) ? 'phpn_own_assign_arr' : 'phpn_own_assign';
        return "if ($f) { $f = 0; $fn($p, PHPN_NULL); } else phpn_assign($p, PHPN_NULL);";
    }

    /**
     * The return of a function: its owning variables are released (in the order of its variables, while those
     * before them hold nothing a check could destruct first); '' if it has none
     */
    private function ownReturnCode(): string
    {
        if (!$this->scope->owned) {
            return '';
        }
        $code = 'int ok_ = 1; ';
        $left = count($this->scope->owned);
        foreach ($this->scope->vars as $name => $v) {
            if ($left === 0) {
                break;
            }
            if (isset($v['static']) || isset($this->scope->kinds[$name]) || $name === 'this') {
                continue;
            }
            if (isset($this->scope->owned[$name])) {
                $f = $this->scope->owned[$name];
                $fn = isset($this->scope->ownedArr[$name]) ? 'phpn_own_release_arr' : 'phpn_own_release';
                $code .= "if ($f && ok_) { $f = 0; $fn({$v['lv']}); } else ok_ = ok_ && PHPN_OWN_PLAIN({$v['lv']}); ";
                $left--;
            } elseif ($v['boxed'] ?? false) {
                $code .= 'ok_ = 0; ';
            } elseif ($v['local'] ?? false) {
                $code .= "ok_ = ok_ && PHPN_OWN_PLAIN({$v['lv']}); ";
            }
        }
        return '{ ' . $code . '(void)ok_; }';
    }
}
