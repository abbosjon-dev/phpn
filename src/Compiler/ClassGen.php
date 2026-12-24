<?php

declare(strict_types=1);

namespace Phpn\Compiler;

use Phpn\Ast as A;

/**
 * Code generation for classes, objects and exceptions.
 * Used from within CodeGen.
 */
trait ClassGen
{
    /** @var array<string, ClassInfo> lowercase name => info */
    private array $classes = [];
    /** names of properties with hooks in some class: no compile-time slot access for $this->name */
    private array $hookedProps = [];
    /**
     * the program makes lazy objects: $this->prop is not compiled to a direct slot access (a lazy object's properties
     * are initialized, or forwarded to a proxy's real instance, by the runtime) and promoted constructor parameters
     * are assigned through it
     */
    private bool $lazyObjects = false;
    /** @var string[] class structures and tables */
    private array $classDefs = [];
    /** @var string[] global inline-cache declarations */
    private array $cacheDecls = [];
    private int $cacheN = 0;
    /** @var string[] code run at program start (static properties) */
    private array $classInit = [];
    /** @var array<array{pop: string, finally: ?array, loops: int}> */
    private array $tryStack = [];

    /* ======================= class model ======================= */

    private function registerClass(A\ClassDecl $d): void
    {
        $lc = strtolower($d->name);
        $short = strtolower(substr(strrchr('\\' . $d->name, '\\'), 1));
        if (!str_contains($d->name, '@') && in_array($short, ['self', 'static', 'parent', 'bool', 'false', 'float', 'int', 'null', 'string', 'true',
            'void', 'never', 'iterable', 'object', 'mixed'], true)) {
            $kind = ($d->flags & A\ClassDecl::INTERFACE) ? 'an interface' : (($d->flags & A\ClassDecl::TRAIT) ? 'a trait'
                : (($d->flags & A\ClassDecl::ENUM) ? 'an enum' : 'a class'));
            $this->error("Cannot use \"" . substr(strrchr('\\' . $d->name, '\\'), 1) . "\" as $kind name as it is reserved", $d);
        }
        foreach (array_merge($d->parent !== null ? [[$d->parent, 'class']] : [], array_map(fn ($i) => [$i, 'interface'], $d->interfaces)) as [$ref, $what]) {
            if (in_array(strtolower(ltrim($ref, '\\')), ['self', 'static', 'parent'], true)) {
                $this->error("Cannot use \"" . ltrim($ref, '\\') . "\" as $what name, as it is reserved", $d);
            }
        }
        if (in_array($lc, ['closure'], true)) {
            $this->error("Cannot use \"{$d->name}\" as a class name as it is reserved", $d);
        }
        if (isset($this->classes[$lc])) {
            $prev = $this->classes[$lc]->decl;
            $kind = ($d->flags & A\ClassDecl::INTERFACE) ? 'interface' : (($d->flags & A\ClassDecl::TRAIT) ? 'trait' : (($d->flags & A\ClassDecl::ENUM) ? 'enum' : 'class'));
            $where = isset($this->files[$prev->fileIdx]) && $prev->line ? ' (previously declared in ' . $this->files[$prev->fileIdx] . ':' . $prev->line . ')' : '';
            $this->error("Cannot redeclare $kind {$d->name}$where", $d);
        }
        $this->classes[$lc] = new ClassInfo($d);
    }

    private function buildAllClasses(): void
    {
        // package classes that extend, implement or use a class of a package that is not installed (an optional
        // dependency, such as illuminate/queue for illuminate/events) are left out: code that uses them throws Error
        do {
            $dropped = false;
            foreach ($this->classes as $lc => $c) {
                $d = $c->decl;
                if (!isset($this->lenientFiles[$d->fileIdx])) {
                    continue;
                }
                foreach (array_merge($d->parent !== null ? [$d->parent] : [], $d->interfaces, $d->traits) as $dep) {
                    if (!isset($this->classes[strtolower(ltrim($dep, '\\'))])) {
                        unset($this->classes[$lc]);
                        $this->stubbed[] = "class {$d->name}: \"$dep\" not found";
                        $dropped = true;
                        break;
                    }
                }
            }
        } while ($dropped);
        foreach ($this->classes as $c) {
            $this->buildClass($c, []);
        }
    }

    private function buildClass(ClassInfo $c, array $stack): void
    {
        if ($c->built) {
            return;
        }
        $d = $c->decl;
        if (isset($stack[$c->lc()])) {
            $this->error("Class {$d->name} cannot extend itself (circular inheritance)", $d);
        }
        $stack[$c->lc()] = true;
        if ($d->flags & A\ClassDecl::ENUM) {
            $this->prepareEnum($c);
        }

        if ($d->parent !== null) {
            $p = $this->classes[strtolower($d->parent)] ?? $this->error("Class \"{$d->parent}\" not found", $d);
            if ($p->isInterface()) {
                $this->error("Class {$d->name} cannot extend interface {$p->name()}", $d);
            }
            if ($p->decl->flags & A\ClassDecl::FINAL) {
                $this->error("Class {$d->name} cannot extend " . (($p->decl->flags & A\ClassDecl::ENUM) ? 'enum' : 'final class') . " {$p->name()}", $d);
            }
            $this->buildClass($p, $stack);
            $c->parent = $p;
            $c->props = $p->props;
            $c->statics = $p->statics;
            $c->methods = $p->methods;
            $c->consts = $p->consts;
            $c->allIfaces = $p->allIfaces;
        }

        $named = [];
        foreach ($d->interfaces as $iname) {
            $i = $this->classes[strtolower($iname)] ?? $this->error("Interface \"$iname\" not found", $d);
            if (!$i->isInterface()) {
                $this->error("{$d->name} cannot implement {$i->name()} - it is not an interface", $d);
            }
            if (isset($named[$i->lc()])) {
                $kind = $c->isInterface() ? 'Interface' : (($d->flags & A\ClassDecl::ENUM) ? 'Enum' : (($d->flags & A\ClassDecl::TRAIT) ? 'Trait' : 'Class'));
                $this->error("$kind {$d->name} cannot implement previously implemented interface {$i->name()}", $d);
            }
            $named[$i->lc()] = true;
            $this->buildClass($i, $stack);
            $c->directIfaces[] = $i;
            $c->allIfaces[$i->lc()] = $i;
            foreach ($i->allIfaces as $k => $v) {
                $c->allIfaces[$k] = $v;
            }
            foreach ($i->consts as $n => $ci) {
                $c->consts[$n] ??= $ci;
            }
            foreach ($i->methods as $lc => $m) {
                $c->methods[$lc] ??= $m;
            }
        }

        if (!$c->isInterface() && !isset($this->lenientFiles[$d->fileIdx])) {
            $this->checkSpecialInterfaces($c);
        }

        if ($d->traits) {
            $this->applyTraits($c, $stack);
        }

        $this->checkConstInheritance($c);
        $own = [];
        foreach ($d->consts as $k) {
            if (isset($own['c:' . $k->name])) {
                $this->error("Cannot redefine class constant {$d->name}::{$k->name}", $k);
            }
            $own['c:' . $k->name] = true;
            $exC = $c->consts[$k->name] ?? null;
            if (isset($k->attrs['override']) && !$c->isTrait() && ($exC === null || $exC['decl'] === $c || $exC['vis'] === A\Vis::PRIVATE)) {
                $this->error("{$d->name}::{$k->name} has #[\\Override] attribute, but no matching parent constant exists", $k);
            }
            $c->consts[$k->name] = ['decl' => $c, 'node' => $k, 'vis' => $k->vis,
                'getter' => 'cc_' . self::mangle($d->name) . '_' . self::mangle($k->name)];
        }

        $props = $d->props;
        foreach ($d->methods as $m) {
            if (strtolower($m->name) === '__construct') {
                foreach ($m->params as $p) {
                    if ($p->promote) {
                        if ($m->abstract || $c->isInterface()) {
                            $this->error('Cannot declare promoted property in an abstract constructor', $p);
                        }
                        $pd = new A\PropDecl($p->name, null, $p->promote, false, $p->promoteReadonly, $p->type);
                        $pd->line = $p->line;
                        $pd->setVis = $p->promoteSetVis;
                        $pd->final = $p->promoteFinal;
                        $pd->hooks = $p->hooks;
                        $pd->virtual = $p->virtual;
                        $props[] = $pd;
                        $promoted = true;
                    }
                }
            }
        }
        if (isset($promoted)) {
            // promoted properties are declared where the constructor is (the order var_dump() & co. show)
            usort($props, fn ($a, $b) => $a->line <=> $b->line);
        }
        $ord = 0;
        foreach ($props as $p) {
            $ord++; // the declaration order (ReflectionClass::getProperties() mixes static and instance properties in it)
            if ($c->isInterface()) {
                if (!$p->hooks) {
                    $this->error('Interfaces may only include hooked properties', $p);
                }
                if ($p->vis !== A\Vis::PUBLIC) {
                    $this->error('Property in interface cannot be protected or private', $p);
                }
                if (isset($p->attrs['override']) && !$this->ifaceHasProp($c, $p->name)) {
                    $this->error("{$d->name}::\${$p->name} has #[\\Override] attribute, but no matching parent property exists", $p);
                }
                continue; // its hooks are abstract methods of the interface
            }
            if (isset($own['p:' . $p->name])) {
                $this->error("Cannot redeclare {$d->name}::\${$p->name}", $p);
            }
            $own['p:' . $p->name] = true;
            if ($p->readonly && $p->type === null) {
                $this->error("Readonly property {$d->name}::\${$p->name} must have type", $p);
            }
            if ($p->setVis !== 0 && $p->type === null) {
                $this->error("Property with asymmetric visibility {$d->name}::\${$p->name} must have type", $p);
            }
            if ($p->final && $p->vis === A\Vis::PRIVATE && !$p->hooks) {
                $this->error('Property cannot be both final and private', $p);
            }
            if ($p->hooks) {
                $this->hookedProps[$p->name] = true;
            }
            $this->checkPropDecl($p, $c);
            // a redeclaration of a parent's property must keep it static or not
            $exS = $c->statics[$p->name] ?? null;
            if ($exS !== null && $exS['vis'] !== A\Vis::PRIVATE && !$p->static) {
                $this->checkPropRedecl($p, $exS, true, $c, $d);
            }
            if ($p->static) {
                foreach ($c->props as $ex) {
                    if ($ex['name'] === $p->name && $ex['vis'] !== A\Vis::PRIVATE) {
                        $this->checkPropRedecl($p, $ex, false, $c, $d);
                    }
                }
                if ($exS !== null && $exS['vis'] !== A\Vis::PRIVATE) {
                    if ($p->vis > $exS['vis']) {
                        $this->error("Access level to {$d->name}::\${$p->name} must be " . A\Vis::name($exS['vis'])
                            . " (as in class {$exS['decl']->name()})" . ($exS['vis'] === A\Vis::PROTECTED ? ' or weaker' : ''), $d);
                    }
                    $this->checkPropRedeclType($p, $exS, $c, $d);
                }
                $c->statics[$p->name] = ['name' => $p->name, 'vis' => $p->vis, 'decl' => $c, 'default' => $p->default,
                    'cvar' => 'sp_' . self::mangle($d->name) . '_' . self::mangle($p->name), 'setVis' => $p->setVis,
                    'type' => $p->type, 'ord' => $ord];
                continue;
            }
            $info = ['name' => $p->name, 'vis' => $p->vis, 'decl' => $c, 'default' => $p->default,
                'type' => $p->type, 'readonly' => $p->readonly, 'setVis' => $p->setVis, 'hooks' => $p->hooks,
                'virtual' => $p->virtual, 'final' => $p->final || $p->setVis === A\Vis::PRIVATE, 'abstract' => $p->abstract,
                'ord' => $ord];
            $slot = null;
            foreach ($c->props as $i => $ex) {
                if ($ex['name'] === $p->name && $ex['vis'] !== A\Vis::PRIVATE) {
                    $this->checkPropRedecl($p, $ex, false, $c, $d);
                    if (!empty($ex['final'])) {
                        $this->error("Cannot override final property {$ex['decl']->name()}::\${$p->name}", $d);
                    }
                    if ($p->vis > $ex['vis']) {
                        $this->error("Access level to {$d->name}::\${$p->name} must be " . A\Vis::name($ex['vis'])
                            . " (as in class {$ex['decl']->name()})" . ($ex['vis'] === A\Vis::PROTECTED ? ' or weaker' : ''), $d);
                    }
                    $this->checkPropRedeclType($p, $ex, $c, $d);
                    $exSet = self::setVisOf($ex);
                    if (self::setVisOf($info) > $exSet && !$ex['virtual']) {
                        $this->error("Set access level of {$d->name}::\${$p->name} must be " . A\Vis::name($exSet) . '(set)'
                            . " (as in class {$ex['decl']->name()})" . ($exSet === A\Vis::PROTECTED ? ' or weaker' : ''), $p);
                    }
                    if (!$p->hooks && !empty($ex['hooks'])) {
                        // a plain redeclaration keeps the parent's hooks
                        $info['hooks'] = $ex['hooks'];
                        $info['virtual'] = $ex['virtual'];
                    } elseif ($p->virtual && empty($ex['virtual']) && empty($ex['abstract'])) {
                        $info['virtual'] = false; // hooks on a parent's backed property: still backed
                    }
                    $slot = $i;
                }
            }
            if (isset($p->attrs['override']) && $slot === null && !$c->isTrait() && !$this->ifaceHasProp($c, $p->name)) {
                $this->error("{$d->name}::\${$p->name} has #[\\Override] attribute, but no matching parent property exists", $p);
            }
            if (!empty($info['virtual']) && $p->default !== null) {
                // checked after inheritance: hooks added to a parent's backed property keep it backed
                $this->error("Cannot specify default value for virtual hooked property {$d->name}::\${$p->name}", $p);
            }
            if ($slot === null) {
                $c->props[] = $info;
            } else {
                $c->props[$slot] = $info;
            }
        }

        foreach ($d->methods as $m) {
            $lc = strtolower($m->name);
            if (isset($own['m:' . $lc])) {
                $this->error("Cannot redeclare {$d->name}::{$m->name}()", $m);
            }
            $own['m:' . $lc] = true;
            $ex = $c->methods[$lc] ?? null;
            if (isset($m->attrs['override']) && !$c->isTrait() && !isset($c->traitAbstract[$lc])
                && ($ex === null || $ex['decl'] === $c || ($ex['vis'] === A\Vis::PRIVATE && !$ex['decl']->isInterface()))) {
                $this->error("{$d->name}::{$m->name}() has #[\\Override] attribute, but no matching parent method exists", $m);
            }
            if ($ex !== null && $ex['decl'] !== $c && !($ex['vis'] === A\Vis::PRIVATE && !$ex['decl']->isInterface())) {
                if ($ex['final']) {
                    $this->error("Cannot override final method {$ex['decl']->name()}::{$ex['name']}()", $m);
                }
                if ($ex['static'] && !$m->static) {
                    $this->error("Cannot make static method {$ex['decl']->name()}::{$ex['name']}() non static in class {$d->name}", $m);
                }
                if (!$ex['static'] && $m->static) {
                    $this->error("Cannot make non static method {$ex['decl']->name()}::{$ex['name']}() static in class {$d->name}", $m);
                }
                // constructors may narrow visibility unless the parent one is abstract or from an interface
                $ctorFree = $lc === '__construct' && empty($ex['abstract']) && !$ex['decl']->isInterface();
                if ($m->vis > $ex['vis'] && !$ctorFree) {
                    $this->error("Access level to {$d->name}::{$m->name}() must be " . A\Vis::name($ex['vis'])
                        . " (as in class {$ex['decl']->name()})" . ($ex['vis'] === A\Vis::PROTECTED ? ' or weaker' : ''), $m);
                }
            }
            if ($m->abstract && !$c->isInterface() && !$c->isAbstract()) {
                $this->error(($d->flags & A\ClassDecl::ENUM ? "Enum method {$d->name}::{$m->name}() must not be abstract"
                    : "Class {$d->name} declares abstract method {$m->name}() and must therefore be declared abstract"), $m);
            }
            if ($m->abstract && $m->vis === A\Vis::PRIVATE) {
                $this->error("Abstract function {$d->name}::{$m->name}() cannot be declared private", $m);
            }
            foreach ($m->params as $p) {
                if ($p->promote && $lc !== '__construct') {
                    $this->error('Cannot declare promoted property outside a constructor', $p);
                }
            }
            $c->methods[$lc] = ['name' => $m->name, 'vis' => $m->vis, 'decl' => $c, 'static' => $m->static,
                'abstract' => $m->abstract, 'final' => $m->final, 'node' => $m,
                'cfn' => $m->abstract ? 'NULL' : 'm_' . self::mangle($d->name) . '_' . self::mangle($lc)];
        }

        if ($d->flags & A\ClassDecl::ENUM) {
            // zend_verify_enum_magic_methods(): only __call, __callStatic, __debugInfo and __invoke are allowed
            foreach (['__construct', '__destruct', '__clone', '__get', '__set', '__unset', '__isset', '__toString',
                         '__serialize', '__unserialize', '__sleep', '__wakeup', '__set_state'] as $magic) {
                if (isset($own['m:' . strtolower($magic)])) {
                    $this->error("Enum {$d->name} cannot include magic method $magic", $d);
                }
            }
        }
        // a class with __toString is automatically Stringable (PHP 8)
        if (isset($c->methods['__tostring']) && isset($this->classes['stringable']) && $c->lc() !== 'stringable') {
            $str = $this->classes['stringable'];
            $c->allIfaces['stringable'] = $str;
        }
        if (!$c->isAbstract() && !$c->isInterface()) {
            $missing = [];
            foreach ($c->methods as $m) {
                if ($m['abstract']) {
                    $hp = $m['node']->hookProp;
                    if ($hp !== null) {
                        // an abstract hook (interface or abstract property) is satisfied by a property with a backing value
                        $f = $c->findProp($hp, $c);
                        if ($f !== null && empty($f[1]["virtual"]) && empty($f[1]["abstract"]) && $f[1]["vis"] <= $m["vis"]) {
                            continue;
                        }
                    }
                    $missing[] = $m['decl']->name() . '::' . $m['name'];
                }
            }
            if ($missing) {
                $n = count($missing);
                if ($d->flags & A\ClassDecl::ENUM) {
                    $this->error("Enum {$d->name} must implement $n abstract method" . ($n > 1 ? 's' : '') . ' (' . implode(', ', $missing) . ')', $d);
                }
                $this->error("Class {$d->name} contains $n abstract method" . ($n > 1 ? 's' : '') .
                    ' and must therefore be declared abstract or implement the remaining method' . ($n > 1 ? 's' : '') . ' (' . implode(', ', $missing) . ')', $d);
            }
        }
        $c->built = true;
    }

    /** the set visibility of a property: private(set) etc., or a public readonly property's implicit protected(set) */
    private static function setVisOf(array $p): int
    {
        if (!empty($p['setVis'])) {
            return $p['setVis'];
        }
        if (!empty($p['readonly']) && $p['vis'] === A\Vis::PUBLIC) {
            return A\Vis::PROTECTED;
        }
        return $p['vis'];
    }

    /** resolve self/static/parent or a name to a class (static -> null: runtime) */
    private function resolveClassName(string $name, A\Node $node, bool $allowStatic = true): ?ClassInfo
    {
        $lc = strtolower(ltrim($name, '\\'));
        $cls = $this->scope->cls;
        if ($cls === null && $this->scope->dynScope && ($lc === 'self' || ($lc === 'static' && $allowStatic))) {
            return null; // a closure created outside a class: the class it is bound to (calledC())
        }
        if ($lc === 'self') {
            return $cls ?? $this->error('Cannot use "self" when no class scope is active', $node);
        }
        if ($lc === 'parent') {
            if (!$cls) {
                $this->error('Cannot use "parent" when no class scope is active', $node);
            }
            return $cls->parent ?? $this->error('Cannot use "parent" when current class scope has no parent', $node);
        }
        if ($lc === 'static') {
            if (!$cls || !$allowStatic) {
                $this->error('Cannot use "static" when no class scope is active', $node);
            }
            return null;
        }
        return $this->classes[$lc] ?? $this->error("Class \"$name\" not found", $node,
            $this->suggest(ltrim(strrchr('\\' . $name, '\\'), '\\'), array_map(fn ($c) => $c->name(), array_values($this->classes)), ''));
    }

    private function scopeC(): string
    {
        if ($this->scope->dynScope) {
            return 'self_->scope'; // a closure created outside a class: its scope once bound (Closure::bind)
        }
        if ($this->scope->scopeExprC !== null) {
            return $this->scope->scopeExprC;
        }
        return $this->scope->cls ? '&' . $this->scope->cls->cname : 'NULL';
    }

    private function calledC(A\Node $node): string
    {
        if ($this->scope->calledC === null && $this->scope->dynScope) {
            return 'phpn_closure_called(self_)';
        }
        if ($this->scope->calledC === null && $this->scope->kind === 'classinit') {
            $this->error($node instanceof A\ClassConstFetch && strtolower($node->name) === 'class'
                ? 'static::class cannot be used for compile-time class name resolution'
                : ($node instanceof A\StaticCall ? '"static" is not allowed in compile-time constants' : '"static::" is not allowed in compile-time constants'), $node);
        }
        return $this->scope->calledC ?? $this->error('Cannot use "static" when no class scope is active', $node);
    }

    private function thisOrNull(): string
    {
        if ($this->scope->dynScope) {
            return 'self_->this_'; // a closure outside a class: $this only once bound (NULL otherwise, no error)
        }
        return $this->scope->thisC ?? 'PHPN_NULL';
    }

    private function newCache(string $type): string
    {
        $n = 'ic' . (++$this->cacheN);
        $this->cacheDecls[] = "static $type $n;";
        return "&$n";
    }

    /* ======================= class code ======================= */

    private function genAllClasses(): void
    {
        foreach ($this->classes as $c) {
            $this->classDefs[] = "PClass {$c->cname};";
        }
        foreach ($this->classes as $c) {
            $this->genClass($c);
        }
    }

    private function withClassScope(ClassInfo $c, callable $fn): mixed
    {
        $saved = [$this->scope, $this->out, $this->indent, $this->loops, $this->tryStack, $this->includeStack, $this->liveTemps];
        $this->liveTemps = [];
        $this->scope = new Scope('classinit', $c->name());
        $this->scope->cls = $c;
        $this->loops = [];
        $this->tryStack = [];
        $this->includeStack = [];
        try {
            return $fn();
        } finally {
            [$this->scope, $this->out, $this->indent, $this->loops, $this->tryStack, $this->includeStack, $this->liveTemps] = $saved;
        }
    }

    /** the names of the traits a declaration uses, for class_uses() (PClass.traits) */
    private function traitTable(A\ClassDecl $d, string $m): string
    {
        if (!$d->traits) {
            return 'NULL';
        }
        $names = array_map(fn ($t) => $this->cStr(($this->classes[strtolower(ltrim($t, '\\'))] ?? null)?->name() ?? ltrim($t, '\\')), $d->traits);
        $this->classDefs[] = "static const char *const traits_{$m}[] = {" . implode(', ', $names) . '};';
        return "traits_$m";
    }

    private function genClass(ClassInfo $c): void
    {
        $d = $c->decl;
        $m = self::mangle($d->name);
        if ($d->flags & A\ClassDecl::TRAIT) {
            // no code for the trait itself — its methods are copied into the classes using it
            $this->classDefs[] = "PClass {$c->cname} = {" . $this->cStr($d->name) . ', NULL, NULL, 0, NULL, 0, NULL, NULL, 0, NULL, 0, NULL, 0, NULL, NULL, NULL, CLS_TRAIT | CLS_ABSTRACT, NULL, '
                . $this->traitTable($d, $m) . ', ' . count($d->traits) . '};';
            return;
        }
        if ($d->flags & A\ClassDecl::ENUM) {
            $this->genEnumMethods($c);
        }
        foreach ($d->methods as $md) {
            if ($md->body !== null) {
                $this->withTypeRetry('m:' . $c->name() . '::' . $md->name, fn () => $this->genMethod($c, $md));
            }
        }

        // constants (lazy getters)
        foreach ($c->consts as $name => $k) {
            if ($k['decl'] !== $c) {
                continue;
            }
            $g = $k['getter'];
            if (isset($k['case'])) {
                $this->genEnumCaseGetter($c, $g, $k['case']);
                continue;
            }
            $val = $this->withClassScope($c, fn () => $this->constExpr($k['node']->value, false));
            $this->protos[] = "static Value $g(void);";
            $this->staticDecls["{$g}_v"] = "static Value {$g}_v;\nstatic bool {$g}_i;";
            $this->gcRoots[] = "{$g}_v";
            $this->defs[] = "static Value $g(void) {\n"
                . "    if (!{$g}_i) { {$g}_i = true; {$g}_v = $val; }\n    return {$g}_v;\n}\n";
        }

        // static properties
        foreach ($c->statics as $s) {
            if ($s['decl'] !== $c) {
                continue;
            }
            // {cvar}_d: the declared default value (ReflectionClass::getDefaultProperties())
            $this->staticDecls[$s['cvar']] = "static Value {$s['cvar']};\nstatic Value {$s['cvar']}_d;";
            $this->gcRoots[] = $s['cvar'];
            $this->gcRoots[] = $s['cvar'] . '_d';
            // a typed static property without a default value starts uninitialized (phpn_static_init_chk)
            $val = $s['default'] ? self::floatDefault($s['type'] ?? null, $this->withClassScope($c, fn () => $this->constExpr($s['default'], false)))
                : (($s['type'] ?? null) !== null ? '(Value){.t = T_UNDEF}' : 'PHPN_NULL');
            $this->classInit[] = "    {$s['cvar']} = phpn_copy({$s['cvar']}_d = $val);";
        }

        // properties and default values
        $propRows = [];
        $init = [];
        foreach ($c->props as $slot => $p) {
            $type = $p['type'] !== null ? $this->cStr($p['type']) : 'NULL';
            $tyC = $p['type'] !== null ? $this->withClassScope($p['decl'], fn () => $this->typeC($p['type'])) : 'NULL';
            $strictP = isset($this->strictFiles[$p['decl']->decl->fileIdx]) ? 'true' : 'false';
            $setVis = self::setVisOf($p);
            $setVis = $setVis !== $p['vis'] ? $setVis : 0;
            $hookFn = function (string $kind) use ($c, $p): string {
                // a parent's private property: its own class's hooks, not those of a same-named property here
                $mi = ($p['vis'] === A\Vis::PRIVATE ? $p['decl'] : $c)->methods[strtolower('$' . $p['name'] . '::' . $kind)] ?? null;
                return $mi && !$mi['abstract'] ? $mi['cfn'] : 'NULL';
            };
            $get = $p['hooks'] ? $hookFn('get') : 'NULL';
            $set = $p['hooks'] ? $hookFn('set') : 'NULL';
            $flags = [];
            if ($get !== 'NULL') {
                $flags[] = 'PF_GET';
            }
            if ($set !== 'NULL') {
                $flags[] = 'PF_SET';
            }
            if (!empty($p['virtual'])) {
                $flags[] = 'PF_VIRTUAL';
            }
            $propRows[] = '{' . $this->cStr($p['name']) . ', ' . strlen($p['name']) . ", {$p['vis']}, &{$p['decl']->cname}, "
                . ($p['readonly'] ? 'true' : 'false') . ", $type, $tyC, $strictP, $setVis, "
                . ($flags ? implode(' | ', $flags) : '0') . ", $get, $set, " . ($p['ord'] ?? 0) . '}';
            if (!empty($p['virtual'])) {
                $val = '(Value){.t = T_UNDEF}';
            } elseif ($p['default'] !== null) {
                $decl = $p['decl'];
                $val = self::floatDefault($p['type'], $this->withClassScope($decl, fn () => $this->constExpr($p['default'], false)));
            } else {
                $val = $p['type'] !== null ? '(Value){.t = T_UNDEF}' : 'PHPN_NULL';
            }
            $init[] = "    p[$slot] = $val;";
        }
        $initFn = 'NULL';
        if ($init) {
            $initFn = "init_$m";
            $this->protos[] = "static void $initFn(Value *p);";
            $this->defs[] = "static void $initFn(Value *p) {\n" . implode("\n", $init) . "\n}\n";
        }

        $methodRows = [];
        foreach ($c->methods as $mi) {
            [$ptab, $pn] = $this->paramTable($mi);
            $methodRows[] = '{' . $this->cStr($mi['name']) . ", {$mi['cfn']}, {$mi['vis']}, &{$mi['decl']->cname}, "
                . ($mi['static'] ? 'true' : 'false') . ', ' . ($mi['abstract'] ? 'true' : 'false') . ", $ptab, $pn, "
                . ($mi['node']->returnType !== null ? $this->cStr($mi['node']->returnType) : 'NULL') . '}';
        }
        $staticRows = [];
        foreach ($c->statics as $name => $s) {
            $sv = !empty($s['setVis']) && $s['setVis'] !== $s['vis'] ? $s['setVis'] : 0;
            if (($s['type'] ?? null) !== null && $s['decl'] === $c) {
                // a typed static property: its type, for the references bound to it (PBox::ty)
                $tyC = $this->withClassScope($c, fn () => $this->typeC($s['type']));
                $strictP = isset($this->strictFiles[$c->decl->fileIdx]) ? 'true' : 'false';
                $this->protos[] = "static const PPropInfo spi_{$s['cvar']};";
                $this->classDefs[] = "static const PPropInfo spi_{$s['cvar']} = {" . $this->cStr((string)$name) . ', ' . strlen((string)$name)
                    . ", {$s['vis']}, &{$c->cname}, false, " . $this->cStr($s['type']) . ", $tyC, $strictP, 0, 0, NULL, NULL};";
            }
            $info = ($s['type'] ?? null) !== null ? "&spi_{$s['cvar']}" : 'NULL';
            $staticRows[] = '{' . $this->cStr((string)$name) . ", &{$s['cvar']}, {$s['vis']}, &{$s['decl']->cname}, $sv, $info, &{$s['cvar']}_d, "
                . ($s['ord'] ?? 0) . '}';
        }
        $constRows = [];
        foreach ($c->consts as $name => $k) {
            $constRows[] = '{' . $this->cStr((string)$name) . ", {$k['getter']}, {$k['vis']}, &{$k['decl']->cname}}";
        }
        $ifaceRows = array_map(fn (ClassInfo $i) => '&' . $i->cname, array_values($c->allIfaces));

        $table = function (string $type, string $name, array $rows): string {
            if (!$rows) {
                return 'NULL';
            }
            $this->classDefs[] = "static $type {$name}[] = {\n    " . implode(",\n    ", $rows) . "\n};";
            return $name;
        };
        $props = $table('const PPropInfo', "props_$m", $propRows);
        $methods = $table('const PMethodInfo', "methods_$m", $methodRows);
        $statics = $table('const PStaticInfo', "statics_$m", $staticRows);
        $consts = $table('const PConstInfo', "consts_$m", $constRows);
        $ifaces = $table('PClass *', "ifaces_$m", $ifaceRows);

        $fnOf = function (string $lc) use ($c): string {
            $mi = $c->methods[$lc] ?? null;
            return $mi && !$mi['abstract'] ? $mi['cfn'] : 'NULL';
        };
        $flags = [];
        if ($c->isAbstract()) {
            $flags[] = 'CLS_ABSTRACT';
        }
        if ($c->isInterface()) {
            $flags[] = 'CLS_INTERFACE';
        }
        if ($d->flags & A\ClassDecl::FINAL) {
            $flags[] = 'CLS_FINAL';
        }
        if ($d->flags & A\ClassDecl::ENUM) {
            $flags[] = 'CLS_ENUM';
        }
        for ($k = $c; $k !== null; $k = $k->parent) {
            if (isset($k->decl->attrs['allowdynamicproperties'])) {
                $flags[] = 'CLS_ALLOW_DYN'; // #[\AllowDynamicProperties] (inherited): no deprecation for dynamic properties
                break;
            }
        }
        $df = (string)($this->files[$d->fileIdx] ?? '');
        $internal = str_starts_with($df, dirname(__DIR__, 2) . '/lib/') || $df === dirname(__DIR__) . '/prelude.php';
        if ($internal) {
            $flags[] = 'CLS_INTERNAL'; // a class of phpn's prelude or lib: an internal class of PHP
        }
        if (($d->flags & (A\ClassDecl::ENUM | A\ClassDecl::READONLY))
            || ($internal && in_array(strtolower($d->name), ['generator', 'fiber', 'weakmap', 'weakreference', 'sensitiveparametervalue'], true))) {
            $flags[] = 'CLS_NO_DYN';
        }
        $traits = $this->traitTable($d, $m);
        $dtor = $c->methods['__destruct'] ?? null;
        if ($dtor && !$dtor['abstract'] && !str_starts_with((string)($this->files[$dtor['node']->fileIdx] ?? ''), dirname(__DIR__, 2) . '/lib/')) {
            // the program's (or a package's) __destruct runs when a discarded call result was the last reference
            // (phpn_discard()); phpn's own classes (PDO...) only free resources in theirs, at the next collection
            $flags[] = 'CLS_EAGER_DTOR';
        }
        $this->classDefs[] = "PClass {$c->cname} = {" . $this->cStr($d->name) . ', '
            . ($c->parent ? '&' . $c->parent->cname : 'NULL') . ", $ifaces, " . count($ifaceRows) . ", $props, " . count($propRows)
            . ", $initFn, $methods, " . count($methodRows) . ", $statics, " . count($staticRows) . ", $consts, " . count($constRows)
            . ', ' . $fnOf('__construct') . ', ' . $fnOf('__tostring') . ', ' . $fnOf('__clone') . ', '
            . ($flags ? implode(' | ', $flags) : '0') . ', ' . $fnOf('__destruct') . ', ' . $traits . ', ' . count($d->traits) . '};';
    }

    /** @var array<string, string> parameter tables already emitted (key: declaring class + method) */
    private array $paramTables = [];

    /**
     * Parameter names of a method (PParamInfo[]): named arguments whose target method is only known at run time
     * are mapped by the signature of the method actually called (phpn_method_call_named).
     * @return array{0: string, 1: int} [C table name or NULL, count]
     */
    private function paramTable(array $mi): array
    {
        $params = $mi['node']->params;
        if (!$params) {
            return ['NULL', 0];
        }
        $key = $mi['decl']->cname . '_' . self::mangle(strtolower($mi['name']));
        if (!isset($this->paramTables[$key])) {
            $rows = [];
            foreach ($params as $p) {
                $rows[] = $this->paramInfoC($p);
            }
            $this->paramTables[$key] = "mp_$key";
            $this->classDefs[] = "static const PParamInfo mp_{$key}[] = {" . implode(', ', $rows) . '};';
        }
        return [$this->paramTables[$key], count($params)];
    }

    /**
     * Package code (CodeGen::$lenientFiles): a method phpn cannot compile — it names a class, function or constant
     * that does not exist (code for another PHP version or an extension) or uses something the compiler does not
     * support — becomes a stub that throws Error when called, as PHP would only fail when the code runs.
     */
    private function genMethod(ClassInfo $c, A\MethodDecl $m): void
    {
        if (!isset($this->lenientFiles[$m->fileIdx])) {
            $this->genMethodBody($c, $m);
            return;
        }
        $saved = [$this->scope, $this->out, $this->indent, $this->loops, $this->tryStack, $this->includeStack, $this->liveTemps];
        $this->liveTemps = [];
        $np = count($this->protos);
        $nd = count($this->defs);
        try {
            $this->genMethodBody($c, $m);
        } catch (\Phpn\CompileError $e) {
            [$this->scope, $this->out, $this->indent, $this->loops, $this->tryStack, $this->includeStack, $this->liveTemps] = $saved;
            $fn = $c->methods[strtolower($m->name)]['cfn'];
            $sig = "static Value $fn(Value this_, PClass *called_, int argc, Value *argv)";
            foreach (['protos' => $np, 'defs' => $nd] as $list => $from) {
                for ($i = count($this->$list) - 1; $i >= $from; $i--) {
                    if (str_starts_with($this->$list[$i], $sig)) {
                        array_splice($this->$list, $i, 1);
                    }
                }
            }
            $where = $c->name() . '::' . $m->name . '()';
            $this->stubbed[] = "$where: " . $e->getMessage();
            $this->protos[] = "$sig;";
            $this->defs[] = "$sig {\n    (void)this_; (void)called_; (void)argc; (void)argv;\n"
                . '    phpn_throwf(&cls_Error, "%s", ' . $this->cStr("$where cannot be used in a phpn build: " . $e->getMessage()) . ");\n}\n";
        }
    }

    private function genMethodBody(ClassInfo $c, A\MethodDecl $m): void
    {
        if ($m->byRefReturn && $m->body !== null) {
            self::markRefReturns($m->body);
        }
        $info = $c->methods[strtolower($m->name)];
        $fn = $info['cfn'];
        $saved = [$this->scope, $this->out, $this->indent, $this->loops, $this->tryStack, $this->includeStack, $this->liveTemps];
        $this->liveTemps = [];
        $this->scope = new Scope('method', $m->name);
        $this->scope->where = ($m->traitName ?? $c->name()) . '::' . $m->name . '()';
        $this->scope->cls = $c;
        $this->scope->calledC = 'called_';
        $this->scope->thisC = $m->static ? null : 'this_';
        $this->scope->thisFixed = !$m->static;
        $this->loops = [];
        $this->tryStack = [];
        $this->includeStack = [];
        $this->out = [];
        $this->indent = 1;
        $this->emit('(void)this_; (void)called_;');
        $this->emitFrame($m->name, $c->name(), $m->static ? '::' : '->', $m->static ? null : '(this_.t == T_OBJECT ? this_.o : NULL)', true, $m->params, in_array($c->name(), ['Generator', 'Fiber'], true));
        $this->emitDeprecated($m->attrs, 'Method ' . $c->name() . '::' . $m->name . '()');
        [$checks, $args] = $this->dynamicParams($c->name() . '::' . $m->name, $m->params, false, decl: $m);
        foreach (explode("\n", rtrim($checks)) as $line) {
            $this->out[] = $line;
        }
        $names = [];
        foreach ($m->params as $i => $p) {
            if ($p->name === 'this') {
                $this->error('Cannot use $this as parameter', $p);
            }
            $names[] = $p->name;
            if ($p->byRef && !$p->variadic) {
                $this->emit('Value *' . $this->bindRefParam($p->name) . " = {$args[$i]};");
            } else {
                $this->emit('Value ' . $this->bindLocal($p->name) . " = {$args[$i]};");
            }
        }
        $display = $c->name() . '::' . $m->name;
        $this->emitVariadicRefWriteback($m->params);
        $this->scope->argvParams = $m->params;
        $this->emitParamChecks($m->params, $display, $m);
        $this->setReturnType($m->returnType, $display, $m);
        if (self::containsYield($m->body)) {
            foreach ($m->params as $p) {
                if ($p->byRef && $p->variadic) {
                    $this->error('Variadic by-reference parameters in generator methods are not supported yet', $p);
                }
            }
            $gb = 'gb_' . self::mangle($d = $c->name()) . '_' . self::mangle(strtolower($m->name));
            // a by-reference parameter: the generator keeps a reference to the caller's storage (phpn_gen_refarg)
            $vals = array_map(fn ($p) => $p->byRef ? 'phpn_gen_refarg(' . $this->var($p->name, 'ptr') . ')' : $this->var($p->name), $m->params);
            $new = $this->genFin("phpn_gen_new($gb, " . count($vals) . ', ' . $this->valueArray($vals) . ', '
                . ($m->static ? 'PHPN_NULL' : 'this_') . ', called_, NULL)', $m->body);
            $this->emit('return ' . ($m->byRefReturn ? "phpn_gen_by_ref($new)" : $new) . ';');
            $sig = "static Value $fn(Value this_, PClass *called_, int argc, Value *argv)";
            $this->protos[] = "$sig;";
            $this->defs[] = "$sig {\n" . implode("\n", $this->out) . "\n}\n";
            [$this->scope, $this->out, $this->indent, $this->loops, $this->tryStack, $this->includeStack, $this->liveTemps] = $saved;
            $this->genGeneratorBody($gb, $m->params, $m->body, $c, !$m->static, true, [], $display,
                ($m->traitName ?? $c->name()) . '::' . $m->name . '()', null, $m->byRefReturn);
            return;
        }
        // constructor property promotion
        foreach ($m->params as $p) {
            if ($p->promote) {
                [$slot, $pi] = $c->findProp($p->name, $c);
                if (!empty($pi['hooks']) || $this->lazyObjects) {
                    $this->emit('phpn_prop_assign(this_, ' . $this->cStr($p->name) . ', ' . strlen($p->name) . ", NULL, &{$c->cname}, phpn_copy("
                        . $this->var($p->name) . '));');
                } else {
                    $this->emit("this_.o->props[$slot] = phpn_copy(" . $this->var($p->name) . ');');
                }
            }
        }
        $locals = $this->bindFunctionScope($m->body, $c->name() . '::' . $m->name, $names);
        $this->scope->paramClasses = $this->stableParamClasses($m->params, $m->body);
        $this->inferTypes($m->params, $m->body, 'm:' . $c->name() . '::' . $m->name);
        $this->typedParamsAlias($m->params);
        foreach ($locals as $l) {
            $this->emit($this->declLine($l));
        }
        $this->escapeIfTry($m->body, $names);
        $this->ownBegin($m->params, $m->body);
        $this->stmts($m->body);
        $this->emitOwnReturn();
        $this->emit($this->implicitReturn());
        $sig = "static Value $fn(Value this_, PClass *called_, int argc, Value *argv)";
        $this->protos[] = "$sig;";
        $this->defs[] = "$sig {\n" . implode("\n", $this->out) . "\n}\n";
        [$this->scope, $this->out, $this->indent, $this->loops, $this->tryStack, $this->includeStack, $this->liveTemps] = $saved;
    }

    /** in a function with try/catch, local variables must live in memory (setjmp/longjmp) */
    private function escapeIfTry(array $body, array $params): void
    {
        $has = false;
        $walk = function (mixed $n) use (&$walk, &$has): void {
            if ($has) {
                return;
            }
            if (is_array($n)) {
                array_walk($n, $walk);
                return;
            }
            if ($n instanceof A\Try_) {
                $has = true;
                return;
            }
            if ($n instanceof A\Node && !($n instanceof A\Closure) && !($n instanceof A\FunctionDecl) && !($n instanceof A\ClassDecl)) {
                foreach (get_object_vars($n) as $k => $v) {
                    if ($k !== 'line') {
                        $walk($v);
                    }
                }
            }
        };
        $walk($body);
        if (!$has) {
            return;
        }
        foreach ($this->scope->vars as $name => $v) {
            if ($v['local']) {
                $this->emit("phpn_escape({$v['ptr']});");
            }
        }
    }

    /* ======================= expressions ======================= */

    /**
     * Call arguments: evaluated left to right, `...$arr` unpacking is supported.
     * @param A\Arg[] $args
     * @param A\Expr[] $leading expressions evaluated before the arguments (e.g. the object)
     * @return array{pre: string, lead: string[], argc: string, argv: string, n: ?int}
     */
    private function callArgs(array $args, array $leading = [], array $refPos = [], bool $named = false): array
    {
        $spread = false;
        foreach ($args as $a) {
            $spread = $spread || $a->unpack;
            if ($a->name !== null) {
                $this->error('Named arguments are not supported for this call (target is not known at compile time)', $a);
            }
        }
        // argument for a by-reference (&) parameter: pass the caller's storage via T_REF
        // ($refPos[-1]: position of a variadic by-reference parameter, it and all the following arguments)
        $argC = function (int $i, A\Expr $x) use ($refPos): string {
            if ((isset($refPos[$i]) || (isset($refPos[-1]) && $i >= $refPos[-1])) && self::isWritable($x) && self::refableArg($x)) {
                // a property or a static property becomes a reference (a typed property keeps checking the writes);
                // so does an array element passed to a generator ('g'), which keeps the reference after the call
                if (($x instanceof A\PropFetch && !$x->nullsafe) || $x instanceof A\StaticPropFetch
                    || ($refPos[$i] ?? null) === 'g' && $x instanceof A\Index) {
                    return 'phpn_mkref(' . $this->refSourcePtr($x, $x) . ')';
                }
                return 'phpn_mkref(' . $this->lvalPtr($x, false, 3) . ')';
            }
            return $this->expr($x);
        };
        if (!$spread) {
            $exprs = $leading;
            $cs = array_map(fn ($x) => $this->expr($x), $leading);
            foreach ($args as $i => $a) {
                $exprs[] = $a->value;
                $cs[] = $argC($i, $a->value);
            }
            [$pre, $c] = $this->ordered($exprs, $cs);
            $lead = array_splice($c, 0, count($leading));
            return ['pre' => $pre, 'lead' => $lead, 'argc' => (string)count($c), 'argv' => $this->valueArray($c), 'n' => count($c)];
        }
        $pre = '';
        $lead = [];
        foreach ($leading as $l) {
            $t = $this->tmp();
            $pre .= "Value $t = " . $this->expr($l) . '; ';
            $lead[] = $t;
        }
        $arr = $this->tmp();
        $pre .= "Value $arr = phpn_arr(8); ";
        foreach ($args as $a) {
            // $named: the call binds string keys of `...$assoc` as named arguments at run time (phpn_*_spread())
            $pre .= ($a->unpack ? ($named ? "phpn_args_spread_named(&$arr, " : "phpn_args_spread(&$arr, ") : "phpn_lit_push(&$arr, ")
                . $this->expr($a->value) . '); ';
        }
        return ['pre' => $pre, 'lead' => $lead, 'argc' => "(int)$arr.a->count", 'argv' => "phpn_args_buf($arr)", 'n' => null];
    }

    /** an argument that can be passed by reference: not an element of a temporary (`f()[0]` is passed by value) */
    private static function refableArg(A\Expr $x): bool
    {
        while ($x instanceof A\Index) {
            $x = $x->base;
        }
        return $x instanceof A\Variable || $x instanceof A\PropFetch || $x instanceof A\StaticPropFetch;
    }

    /** Positions of by-reference parameters by method name (across all classes) */
    private function methodRefPos(string $lc): array
    {
        $pos = [];
        foreach ($this->classes as $c) {
            $m = $c->methods[$lc] ?? null;
            if ($m === null) {
                continue;
            }
            foreach ($m['node']->params as $i => $p) {
                if ($p->byRef) {
                    $pos[$p->variadic ? -1 : $i] = $p->variadic ? min($i, $pos[-1] ?? $i) : true;
                }
            }
        }
        // generator methods: 'g' (callArgs() makes an array element a reference)
        foreach ($this->genMethodRefParams[$lc] ?? [] as $i => $_) {
            $pos[$i] = 'g';
        }
        return $pos;
    }

    /** by-reference positions of a known method: 'g' for those of a generator (see callArgs()) */
    private function methodNodeRefPos(A\MethodDecl $m): array
    {
        $pos = self::paramRefPos($m->params);
        if ($m->body !== null && self::containsYield($m->body)) {
            foreach ($pos as $i => $v) {
                if ($i >= 0) {
                    $pos[$i] = 'g';
                }
            }
        }
        return $pos;
    }

    private static function paramRefPos(array $params): array
    {
        $pos = [];
        foreach ($params as $i => $p) {
            if ($p->byRef) {
                $pos[$p->variadic ? -1 : $i] = $p->variadic ? $i : true;
            }
        }
        return $pos;
    }

    /**
     * Reorder named arguments into positional order.
     * Gaps: the default value expression if $direct (function with C parameters), otherwise DefaultArg (T_UNDEF).
     * @param A\Arg[] $args
     * @param A\Param[] $params
     * @return A\Arg[]
     */
    private function bindNamedArgs(array $args, array $params, string $display, A\Node $node, bool $direct): array
    {
        $hasNamed = false;
        foreach ($args as $a) {
            $hasNamed = $hasNamed || $a->name !== null;
        }
        if (!$hasNamed) {
            return $args;
        }
        $positional = [];
        $named = [];
        foreach ($args as $a) {
            if ($a->name === null) {
                if ($named) {
                    $this->error('Cannot use positional argument after named argument', $a);
                }
                $positional[] = $a;
            } else {
                if (isset($named[$a->name])) {
                    $this->error("Named parameter \${$a->name} overwrites previous argument", $a);
                }
                $named[$a->name] = $a;
            }
        }
        $out = $positional;
        $last = count($positional) - 1;
        $np = count($params);
        if ($named && $np > 0 && $params[$np - 1]->variadic && count($positional) >= $np) {
            // positional arguments have reached the variadic: named ones also go into the variadic array (with keys)
            $items = [];
            foreach ($named as $nm => $a) {
                $items[] = new A\ArrayItem(new A\StrLit($nm), $a->value);
            }
            $out[] = new A\Arg(new A\Call('__named_bag', [new A\Arg(new A\ArrayLit($items))]));
            return $out;
        }
        for ($i = count($positional); $i < count($params); $i++) {
            $p = $params[$i];
            if ($p->variadic) {
                if ($named) {
                    // remaining named arguments go into the variadic array with keys (PHP 8.1): a keyed array is passed
                    $items = [];
                    foreach ($named as $nm => $a) {
                        $items[] = new A\ArrayItem(new A\StrLit($nm), $a->value);
                    }
                    $out[$i] = new A\Arg(new A\Call('__named_bag', [new A\Arg(new A\ArrayLit($items))]));
                    $last = $i;
                    $named = [];
                }
                break;
            }
            if (isset($named[$p->name])) {
                $out[$i] = new A\Arg($named[$p->name]->value);
                unset($named[$p->name]);
                $last = $i;
            } else {
                $out[$i] = null;
            }
        }
        foreach ($named as $n => $a) {
            if (isset(array_column(array_map(fn ($p) => ['n' => $p->name], $params), 'n', 'n')[$n])) {
                $this->error("Named parameter \$$n overwrites previous argument", $a);
            }
            $this->error("Unknown named parameter \$$n", $a);
        }
        $out = array_slice($out, 0, $last + 1);
        foreach ($out as $i => $a) {
            if ($a !== null) {
                continue;
            }
            $p = $params[$i];
            if ($p->default === null) {
                $this->error("$display(): Argument #" . ($i + 1) . " (\${$p->name}) not passed", $node);
            }
            $out[$i] = new A\Arg($direct ? $p->default : new A\DefaultArg());
        }
        return array_values($out);
    }

    private function checkMethodArgs(array $mi, int $n, A\Node $node, string $display): void
    {
        if ($this->lateErrors) {
            return; // the method checks its arguments when it runs (in its own frame, as PHP does)
        }
        $required = 0;
        foreach ($mi['node']->params as $i => $p) {
            if ($p->default === null && !$p->variadic) {
                $required = $i + 1;
            }
        }
        if ($n < $required) {
            $total = count($mi['node']->params);
            $this->error("Too few arguments to function $display(), $n passed" . $this->passedIn($node) . ' and ' .
                ($required === $total ? 'exactly' : 'at least') . " $required expected", $node);
        }
    }

    /** the class that first declared a method (PHP checks protected access against this root prototype class) */
    private function rootDecl(array $mi): ClassInfo
    {
        $root = $mi['decl'];
        for ($p = $root->parent; $p; $p = $root->parent) {
            $pm = $p->methods[strtolower($mi['name'])] ?? null;
            if ($pm === null || $pm['vis'] === A\Vis::PRIVATE) {
                break;
            }
            $root = $pm['decl'];
        }
        return $root;
    }

    private function checkMethodAccess(array $mi, ClassInfo $target, A\Node $node): void
    {
        if (!ClassInfo::canAccess($mi['vis'], $mi['decl'], $this->scope->cls)
            && ($mi['vis'] !== A\Vis::PROTECTED || !ClassInfo::canAccess($mi['vis'], $this->rootDecl($mi), $this->scope->cls))) {
            $where = $this->scope->cls ? 'scope ' . $this->scope->cls->name() : 'global scope';
            $this->error('Call to ' . A\Vis::name($mi['vis']) . " method {$target->name()}::{$mi['name']}() from $where", $node);
        }
    }

    private function newExpr(A\New_ $e): string
    {
        $o = $this->tmp();
        // in the library files that stand in for PHP's C functions the object (an exception) gets the caller's line
        $line = $this->isInternalFile($e->fileIdx) ? '' : 'phpn_line = ' . CodeGen::loc($e->fileIdx, $e->line) . ';';
        if (is_string($e->class)) {
            $lcNew = strtolower(ltrim($e->class, '\\'));
            if ($lcNew === 'closure' && !isset($this->classes['closure'])) {
                return "({ $line phpn_throwf(&cls_Error, \"Instantiation of class Closure is not allowed\"); PHPN_NULL; })";
            }
            if (in_array($lcNew, ['generator', 'fibererror'], true) && isset($this->classes[$lcNew])
                && $this->isLibFile($this->classes[$lcNew]->decl->fileIdx) && !$this->isInternalFile($e->fileIdx)) {
                $n = $this->classes[$lcNew]->name();
                return "({ $line phpn_throwf(&cls_Error, \"The \\\"$n\\\" class is reserved for internal use and cannot be manually instantiated\"); PHPN_NULL; })";
            }
            $info = $this->resolveClassName($e->class, $e);
            if ($info !== null) {
                if ($info->isInterface()) {
                    $this->error("Cannot instantiate interface {$info->name()}", $e);
                }
                if ($info->decl->flags & A\ClassDecl::ENUM) {
                    $this->error("Cannot instantiate enum {$info->name()}", $e);
                }
                if ($info->decl->flags & A\ClassDecl::TRAIT) {
                    $this->error("Cannot instantiate trait {$info->name()}", $e);
                }
                if ($info->isAbstract()) {
                    $this->error("Cannot instantiate abstract class {$info->name()}", $e);
                }
                $ctor = $info->methods['__construct'] ?? null;
                $call = '';
                if ($ctor !== null) {
                    if (!ClassInfo::canAccess($ctor['vis'], $ctor['decl'], $this->scope->cls)) {
                        $where = $this->scope->cls ? 'scope ' . $this->scope->cls->name() : 'global scope';
                        $this->error('Call to ' . A\Vis::name($ctor['vis']) . " {$info->name()}::__construct() from $where", $e);
                    }
                    $params = $ctor['node']->params;
                    $cargs = $this->bindNamedArgs($e->args, $params, $info->name() . '::__construct', $e, false);
                    $a = $this->callArgs($cargs, [], self::paramRefPos($params), true);
                    if ($a['n'] !== null) {
                        $this->checkMethodArgs($ctor, $a['n'], $e, $info->name() . '::__construct');
                        $call = "{$a['pre']}{$ctor['cfn']}($o, &{$info->cname}, {$a['argc']}, {$a['argv']}); ";
                    } else {
                        $call = "{$a['pre']}phpn_ctor_spread($o, &{$info->cname}, {$a['argc']}, {$a['argv']}); ";
                    }
                }
                // phpn_tmp_take(): the temporary outlives the constructor call in a stack slot of this frame, cleared
                // after it (a stale copy would keep the object alive for the conservative scan of a __destruct check)
                return "({ $line Value $o = phpn_new(&{$info->cname}); $call" . ($call !== '' ? "phpn_tmp_take(&$o); })" : "$o; })");
            }
            $clsExpr = $this->calledC($e);
        } else {
            $clsExpr = 'phpn_class_of_value(' . $this->expr($e->class) . ')';
        }
        $k = $this->tmp();
        $args = $e->args;
        if (self::hasNamedArgs($args)) {
            // new static(name: ...) / new $cls(name: ...): bind by the constructors it can reach, else at run time
            $isStatic = is_string($e->class) && strtolower($e->class) === 'static';
            $sig = $isStatic ? $this->namedSignature('__construct', $this->scope->cls) : null;
            if ($sig !== null) {
                $args = $this->bindNamedArgs($args, $sig, '__construct', $e, false);
            } else {
                $r = $this->namedRuntimeArgs($args, [], '__construct', $e);
                $cache = $this->newCache('PMethodCache');
                return "({ $line PClass *$k = $clsExpr; Value $o = phpn_new($k); {$r['pre']}"
                    . "if ({$k}->ctor) phpn_method_call_named($o, \"__construct\", 11, $cache, " . $this->scopeC()
                    . ", {$r['npos']}, {$r['av']}, {$r['nn']}, {$r['names']}, {$r['av']} + {$r['npos']}); $o; })";
            }
        }
        $a = $this->callArgs($args, [], $this->methodRefPos('__construct'), true);
        $acc = "if ({$k}->ctor) phpn_ctor_access($k, " . $this->scopeC() . '); ';
        if ($a['n'] === null) {
            return "({ $line PClass *$k = $clsExpr; {$acc}Value $o = phpn_new($k); {$a['pre']}phpn_ctor_spread($o, $k, {$a['argc']}, {$a['argv']}); phpn_tmp_take(&$o); })";
        }
        return "({ $line PClass *$k = $clsExpr; {$acc}Value $o = phpn_new($k); {$a['pre']}"
            . "if ({$k}->ctor) {$k}->ctor($o, $k, {$a['argc']}, {$a['argv']}); phpn_tmp_take(&$o); })";
    }

    private function isThis(A\Expr $e): bool
    {
        return $e instanceof A\Variable && $e->name === 'this';
    }

    /** slot known at compile time for $this->x (or null) */
    private function thisSlot(A\PropFetch $e, bool $forWrite): ?int
    {
        if ($this->lazyObjects || !$this->isThis($e->obj) || !is_string($e->name) || $e->nullsafe || !$this->scope->cls || $this->scope->thisC === null
            || !$this->scope->thisFixed) {
            return null;
        }
        $f = $this->scope->cls->findProp($e->name, $this->scope->cls);
        if ($f === null) {
            return null;
        }
        [$slot, $p] = $f;
        if (!ClassInfo::canAccess($p['vis'], $p['decl'], $this->scope->cls)) {
            return null;
        }
        // hooks (in this class or any subclass) run through the runtime, which also knows when a hook reads its own
        // backing value
        if (isset($this->hookedProps[$e->name])) {
            return null;
        }
        if ($forWrite && ($p['readonly'] || !ClassInfo::canAccess(self::setVisOf($p), $p['decl'], $this->scope->cls))) {
            return null;
        }
        return $slot;
    }

    /**
     * $param->x read where $param is a class-typed parameter the body never rebinds: the slot, when every compiled class
     * the object can be (that class and its subclasses) has the property accessible from here in the same slot and
     * without hooks; [slot, guard] (the guard sends null and classes declared by eval()'d code to the runtime)
     */
    private function paramSlot(A\PropFetch $e): ?array
    {
        if ($this->lazyObjects || !is_string($e->name) || $e->nullsafe || !$e->obj instanceof A\Variable
            || !isset($this->scope->paramClasses[$e->obj->name]) || isset($this->hookedProps[$e->name])) {
            return null;
        }
        $c = $this->scope->paramClasses[$e->obj->name];
        if ($c->isInterface() || $c->isTrait()) {
            return null;
        }
        $sc = $this->scope->cls;
        $slot = null;
        foreach ($this->classes as $k) {
            if ($k !== $c && !$k->isSubclassOf($c)) {
                continue;
            }
            $f = $k->findProp($e->name, $sc);
            if ($f === null || !ClassInfo::canAccess($f[1]['vis'], $f[1]['decl'], $sc) || ($slot !== null && $f[0] !== $slot)) {
                return null;
            }
            $slot = $f[0];
        }
        if ($slot === null) {
            return null;
        }
        $guard = ($c->decl->flags & A\ClassDecl::FINAL) ? '%o.t == T_OBJECT' : '%o.t == T_OBJECT && !(%o.o->cls->flags & CLS_INTERP)';
        return [$slot, $this->scope->paramGuard !== null ? "$guard && {$this->scope->paramGuard}" : $guard];
    }

    private function propName(string|A\Expr $name): array
    {
        if (is_string($name)) {
            return ['', $this->cStr($name), (string)strlen($name)];
        }
        $t = $this->tmp();
        return ["Value $t = phpn_to_str(" . $this->expr($name) . '); ', "$t.s->data", "$t.len"];
    }

    private function propFetch(A\PropFetch $e, bool $quiet = false): string
    {
        $slot = $this->thisSlot($e, false);
        if ($slot !== null) {
            return ($quiet ? 'phpn_slot_get_quiet(' : 'phpn_slot_get(') . $this->scope->thisC . ", $slot)";
        }
        [$pre, $n, $len] = $this->propName($e->name);
        $cache = is_string($e->name) ? $this->newCache('PPropCache') : 'NULL';
        $fn = $quiet ? 'phpn_prop_get_quiet' : 'phpn_prop_get';
        $o = $this->tmp();
        $obj = $quiet ? $this->quiet($e->obj) : $this->expr($e->obj);
        $call = "$fn($o, $n, $len, $cache, " . $this->scopeC() . ')';
        if (($ps = $this->paramSlot($e)) !== null) {
            [$slot, $guard] = $ps;
            $get = ($quiet ? 'phpn_slot_get_quiet(' : 'phpn_slot_get(') . "$o, $slot)";
            return "({ Value $o = $obj; (" . str_replace('%o', $o, $guard) . ") ? $get : $call; })";
        }
        if ($e->nullsafe) {
            return "({ Value $o = $obj; $o.t == T_NULL ? PHPN_NULL : ({ $pre$call; }); })";
        }
        return "({ Value $o = $obj; $pre$call; })";
    }

    /** $rw: a compound assignment or ++/-- (the property is read, then written directly) */
    private function propPtr(A\PropFetch $e, bool $rw = false): string
    {
        if ($e->nullsafe) {
            $this->error("Can't use nullsafe operator in write context", $e);
        }
        $slot = $this->thisSlot($e, true);
        if ($slot !== null) {
            // the slot, or the box of a property that is a reference; a compound assignment first reads it (an
            // unset() property warns, an uninitialized typed one throws)
            return $rw ? 'phpn_pslot_rw(' . $this->scope->thisC . ", $slot)"
                : 'phpn_pslot(&' . $this->scope->thisC . ".o->props[$slot])";
        }
        [$pre, $n, $len] = $this->propName($e->name);
        $cache = is_string($e->name) ? $this->newCache('PPropCache') : 'NULL';
        $o = $this->tmp();
        $fn = $rw ? 'phpn_prop_rw' : 'phpn_prop_w';
        return "({ Value $o = " . $this->expr($e->obj) . "; {$pre}$fn($o, $n, $len, $cache, " . $this->scopeC() . '); })';
    }

    /** a property that has hooks in some class: a compound assignment calls get, then set */
    private function isHookedFetch(A\Expr $e): bool
    {
        return $e instanceof A\PropFetch && is_string($e->name) && isset($this->hookedProps[$e->name]);
    }

    /** read-modify-write of a hooked property: $combine(current C value) gives the new value; the result is the new
     * value, or the old one with $returnOld (post-increment) */
    private function hookedRmw(A\PropFetch $e, callable $combine, bool $returnOld = false): string
    {
        if ($e->nullsafe) {
            $this->error("Can't use nullsafe operator in write context", $e);
        }
        $o = $this->tmp();
        $cur = $this->tmp();
        $nv = $this->tmp();
        $n = $this->cStr($e->name);
        $len = strlen($e->name);
        $scope = $this->scopeC();
        return "({ Value $o = " . $this->expr($e->obj) . "; Value $cur = phpn_prop_get_slow($o, $n, $len, NULL, $scope); "
            . "Value $nv = " . $combine($cur) . "; phpn_prop_assign($o, $n, $len, NULL, $scope, $nv); "
            . ($returnOld ? $cur : $nv) . '; })';
    }

    /** $obj->x = v (__set is supported) */
    private function propAssign(A\PropFetch $e, string $cval): string
    {
        if ($e->nullsafe) {
            $this->error("Can't use nullsafe operator in write context", $e);
        }
        $v = $this->tmp();
        $o = $this->tmp();
        [$pre, $n, $len] = $this->propName($e->name);
        $cache = is_string($e->name) ? $this->newCache('PPropCache') : 'NULL';
        // the top level of a program with destructors: the out-of-line write, so the inlined fast path leaves no
        // object pointers in phpn_main's frame for a __destruct check to find
        $fn = $this->scope->kind === 'main' && $this->programHasDestructor() ? 'phpn_prop_assign_slow' : 'phpn_prop_assign';
        $obj = $this->expr($e->obj);
        if ($e->obj instanceof A\Index && $e->obj->key !== null && $e->obj->base instanceof A\Variable && $e->obj->base->name !== 'this') {
            // $str[0]->p = v: an Error before the offset is read
            $obj = '({ if (phpn_deref(' . $this->expr($e->obj->base) . ").t == T_STRING) phpn_stroff_error(0); $obj; })";
        }
        return "({ Value $v = $cval; Value $o = $obj; {$pre}$fn($o, $n, $len, $cache, "
            . $this->scopeC() . ", $v); })";
    }

    /* ---------------- named arguments for methods ----------------
     * PHP maps named arguments by the signature of the method actually called. When every method that the call can
     * reach has the same parameter names, the arguments are put in order at compile time (no run-time cost). Which
     * methods a call can reach: with a receiver of known class (`$this` in a method, a parameter with a class type that
     * is never rebound, `new C`, a typed property of such a receiver) — that class's method and the overrides in its
     * subclasses; otherwise — the methods of that name in all classes. If their parameter names differ, the call is
     * dispatched at run time (phpn_method_call_named) using the parameter tables of the class metadata.
     */

    /** class of a receiver expression when it is known at compile time (the object is that class or a subclass) */
    private function receiverClass(A\Expr $e): ?ClassInfo
    {
        if ($e instanceof A\Variable) {
            if ($e->name === 'this') {
                // not in closures: Closure::bind() can change $this
                return $this->scope->kind === 'method' && $this->scope->thisC !== null ? $this->scope->cls : null;
            }
            // (a closure's: only under its scope guard, see paramSlot() and devirtualize())
            return $this->scope->paramGuard === null ? $this->scope->paramClasses[$e->name] ?? null : null;
        }
        if ($e instanceof A\New_ && is_string($e->class)) {
            $lc = strtolower(ltrim($e->class, '\\'));
            return match ($lc) {
                'self', 'static' => $this->scope->cls,
                'parent' => $this->scope->cls?->parent,
                default => $this->classes[$lc] ?? null,
            };
        }
        if ($e instanceof A\PropFetch && is_string($e->name)) {
            $r = $this->receiverClass($e->obj);
            $f = $r?->findProp($e->name, $this->scope->cls);
            return $f === null ? null : $this->classOfType($f[1]['type'] ?? null, $f[1]['decl']);
        }
        return null;
    }

    /** a declared type that is a single class (`Foo`, `?Foo`, `self`) -> its ClassInfo */
    private function classOfType(?string $type, ?ClassInfo $self): ?ClassInfo
    {
        if ($type === null || str_contains($type, '|') || str_contains($type, '&')) {
            return null;
        }
        $lc = strtolower(ltrim(ltrim($type, '?'), '\\'));
        return match ($lc) {
            'self', 'static' => $self,
            'parent' => $self?->parent,
            default => $this->classes[$lc] ?? null,
        };
    }

    /**
     * Parameters typed with a class that the body never rebinds (assignment, foreach, reference, global/static,
     * catch, unset, by-reference argument): inside the function the variable always holds that class (or null).
     * @param A\Param[] $params
     * @return array<string, ClassInfo>
     */
    private function stableParamClasses(array $params, array $body): array
    {
        $out = [];
        foreach ($params as $p) {
            if ($p->byRef || $p->variadic) {
                continue;
            }
            $info = $this->classOfType($p->type, $this->scope->cls);
            if ($info !== null) {
                $out[$p->name] = $info;
            }
        }
        if (!$out) {
            return [];
        }
        $bad = [];
        $mark = function (?A\Expr $t) use (&$mark, &$bad): void {
            while ($t instanceof A\Index) {
                $t = $t->base;
            }
            if ($t instanceof A\Variable) {
                $bad[$t->name] = true;
            } elseif ($t instanceof A\ArrayLit) {
                foreach ($t->items as $it) {
                    if ($it !== null) {
                        $mark($it->value);
                    }
                }
            }
        };
        $walk = function (mixed $n) use (&$walk, &$bad, $mark): void {
            if (is_array($n)) {
                array_walk($n, $walk);
                return;
            }
            if (!$n instanceof A\Node || $n instanceof A\FunctionDecl || $n instanceof A\ClassDecl) {
                return;
            }
            if ($n instanceof A\VarVar || $n instanceof A\DynEval || $n instanceof A\DynInclude
                || ($n instanceof A\Call && in_array(Builtins::resolve(strtolower(ltrim($n->fallback ?? $n->name, '\\'))),
                    ['extract', 'parse_str', 'mb_parse_str'], true))) {
                $bad['*'] = true; // variables by name at run time: any parameter may be rebound
            } elseif ($n instanceof A\Assign || $n instanceof A\IncDec) {
                $mark($n->target);
            } elseif ($n instanceof A\AssignRef) {
                $mark($n->target);
                $mark($n->source);
            } elseif ($n instanceof A\Foreach_) {
                $mark($n->keyVar);
                $mark($n->valueVar);
                if ($n->byRef) {
                    $mark($n->subject);
                }
            } elseif ($n instanceof A\Unset_) {
                foreach ($n->targets as $t) {
                    $mark($t);
                }
            } elseif ($n instanceof A\Global_) {
                foreach ($n->names as $g) {
                    $bad[$g] = true;
                }
            } elseif ($n instanceof A\StaticVar) {
                foreach ($n->vars as $v) {
                    $bad[$v[0]] = true;
                }
            } elseif ($n instanceof A\CatchClause && $n->var !== null) {
                $bad[$n->var] = true;
            } elseif ($n instanceof A\ClosureUse && $n->byRef) {
                $bad[$n->name] = true;
            } elseif ($n instanceof A\Call || $n instanceof A\MethodCall || $n instanceof A\StaticCall || $n instanceof A\New_
                || $n instanceof A\CallValue) {
                // a bare variable passed where the callee may take it by reference
                $mayRef = match (true) {
                    $n instanceof A\Call => isset(Builtins::REF_FUNCS[Builtins::resolve(strtolower(ltrim($n->name, '\\')))])
                        || isset($this->functions[strtolower(ltrim($n->name, '\\'))])
                            && self::paramRefPos($this->functions[strtolower(ltrim($n->name, '\\'))]->params) !== []
                        || ($n->fallback !== null && isset($this->functions[strtolower($n->fallback)])),
                    $n instanceof A\MethodCall => !is_string($n->name) || $this->methodRefPos(strtolower($n->name)) !== [],
                    $n instanceof A\StaticCall => $this->methodRefPos(strtolower($n->name)) !== [],
                    $n instanceof A\New_ => $this->methodRefPos('__construct') !== [],
                    default => true,
                };
                if ($mayRef) {
                    foreach ($n->args as $a) {
                        $mark($a->value);
                    }
                }
            }
            foreach (get_object_vars($n) as $k => $c) {
                if ($k !== 'line' && (is_array($c) || $c instanceof A\Node)) {
                    $walk($c);
                }
            }
        };
        $walk($body);
        return isset($bad['*']) ? [] : array_diff_key($out, $bad);
    }

    /** what must agree for compile-time binding: parameter names, which are optional, the variadic one */
    private static function sigKey(array $params): string
    {
        return implode(',', array_map(fn ($p) => ($p->variadic ? '...' : '') . $p->name . ($p->default !== null ? '?' : ''), $params));
    }

    /**
     * The parameter list that named arguments of a call to method $lc can be bound with at compile time, or null
     * (the methods the call can reach have different signatures: bind at run time).
     */
    private function namedSignature(string $lc, ?ClassInfo $recv): ?array
    {
        $cands = [];
        foreach ($this->classes as $c) {
            if (isset($c->methods[$lc]) && ($recv === null || $c === $recv || $c->isSubclassOf($recv))) {
                $cands[] = $c->methods[$lc];
            }
        }
        // the calling class's private method takes precedence (as in resolve_method)
        $sc = $this->scope->cls;
        if ($recv !== null && $sc !== null && isset($sc->methods[$lc]) && $sc->methods[$lc]['vis'] === A\Vis::PRIVATE
            && $sc->methods[$lc]['decl'] === $sc && ($recv->isSubclassOf($sc) || $sc->isSubclassOf($recv))) {
            $cands[] = $sc->methods[$lc];
        }
        if (!$cands) {
            return null;
        }
        $key = self::sigKey($cands[0]['node']->params);
        foreach ($cands as $m) {
            if (self::sigKey($m['node']->params) !== $key) {
                return null;
            }
        }
        return $cands[0]['node']->params;
    }

    private static function hasNamedArgs(array $args): bool
    {
        foreach ($args as $a) {
            if ($a->name !== null) {
                return true;
            }
        }
        return false;
    }

    /**
     * Arguments for a run-time named call: positional ones first, then the named values (in source order).
     * @return array{pre: string, lead: string[], av: string, npos: int, nn: int, names: string}
     */
    private function namedRuntimeArgs(array $args, array $leading, string $lc, A\Node $node): array
    {
        $flat = [];
        $names = [];
        $refPos = $this->methodRefPos($lc);
        $refNames = [];
        foreach ($this->classes as $c) {
            foreach (($c->methods[$lc]['node'] ?? null)?->params ?? [] as $p) {
                if ($p->byRef) {
                    $refNames[$p->name] = true;
                }
            }
        }
        $npos = 0;
        foreach ($args as $a) {
            if ($a->unpack) {
                $this->error('Argument unpacking together with named arguments is not supported when the method is resolved at run time', $a);
            }
            if ($a->name === null) {
                if ($names) {
                    $this->error('Cannot use positional argument after named argument', $a);
                }
                $npos++;
            } else {
                if (in_array($a->name, $names, true)) {
                    $this->error("Named parameter \${$a->name} overwrites previous argument", $a);
                }
                if (isset($refNames[$a->name])) {
                    $refPos[count($flat)] = true;
                }
                $names[] = $a->name;
            }
            $flat[] = new A\Arg($a->value);
        }
        foreach (array_keys($refPos) as $i) {
            if ($i >= $npos && !isset($refNames[$names[$i - $npos] ?? ''])) {
                unset($refPos[$i]);
            }
        }
        $a = $this->callArgs($flat, $leading, $refPos);
        $av = $this->tmp();
        $namesC = '(const char *const[]){' . implode(', ', array_map(fn ($n) => $this->cStr($n), $names)) . '}';
        return ['pre' => $a['pre'] . "Value *$av = {$a['argv']}; ", 'lead' => $a['lead'], 'av' => $av, 'npos' => $npos,
            'nn' => count($names), 'names' => $namesC];
    }

    private function methodCall(A\MethodCall $e): string
    {
        $args = $e->args;
        if (self::hasNamedArgs($args)) {
            $sig = is_string($e->name) ? $this->namedSignature(strtolower($e->name), $this->receiverClass($e->obj)) : null;
            if ($sig !== null) {
                $args = $this->bindNamedArgs($args, $sig, (string)$e->name, $e, false);
            } else {
                // the methods the call can reach map the names differently: the called method's own signature decides
                if (!is_string($e->name)) {
                    $this->error('Named arguments are not supported with a dynamic method name', $e);
                }
                $r = $this->namedRuntimeArgs($args, [$e->obj], strtolower($e->name), $e);
                $o = $this->tmp();
                $cache = $this->newCache('PMethodCache');
                $call = "phpn_method_call_named($o, " . $this->cStr($e->name) . ', ' . strlen($e->name) . ", $cache, " . $this->scopeC()
                    . ", {$r['npos']}, {$r['av']}, {$r['nn']}, {$r['names']}, {$r['av']} + {$r['npos']})";
                if ($e->nullsafe) {
                    return "({ {$r['pre']}Value $o = {$r['lead'][0]}; $o.t == T_NULL ? PHPN_NULL : $call; })";
                }
                return "({ {$r['pre']}Value $o = {$r['lead'][0]}; $call; })";
            }
        }
        if ($e->name instanceof A\IntLit || $e->name instanceof A\FloatLit || $e->name instanceof A\BoolLit || $e->name instanceof A\NullLit
            || ($e->name instanceof A\ConstFetch && in_array(strtolower(ltrim($e->name->name, '\\')), ['true', 'false', 'null'], true))) {
            $this->error('Method name must be a string', $e);
        }
        $a = $this->callArgs($args, [$e->obj], is_string($e->name) ? $this->methodRefPos(strtolower($e->name)) : [], true);
        $obj = $a['lead'][0];
        $o = $this->tmp();
        if (is_string($e->name)) {
            [$npre, $n, $len] = $this->propName($e->name);
        } else {
            // $obj->$name(): the name must be a string (a closure or callable array is not called this way)
            $nt = $this->tmp();
            [$npre, $n, $len] = ["Value $nt = phpn_method_name(" . $this->expr($e->name) . '); ', "$nt.s->data", "$nt.len"];
        }
        $cache = is_string($e->name) ? $this->newCache('PMethodCache') : 'NULL';
        $call = ($a['n'] === null ? 'phpn_method_call_spread(' : 'phpn_method_call(') . "$o, $n, $len, $cache, " . $this->scopeC() . ", {$a['argc']}, {$a['argv']})";
        $dv = is_string($e->name) && $a['n'] !== null && !$e->nullsafe ? $this->devirtualize($e->obj, strtolower($e->name)) : null;
        if ($dv !== null) {
            // bound at compile time: a direct call (the C compiler can inline it); the guard sends objects the
            // compile-time view does not cover (null, classes declared by eval()'d code) through the inline cache
            [$cfn, $guard] = $dv;
            $direct = "$cfn($o, $o.o->cls, {$a['argc']}, {$a['argv']})";
            if ($guard === null) {
                return "({ {$a['pre']}Value $o = $obj; $direct; })";
            }
            $av = $this->tmp();
            $guard = str_replace('%o', $o, $guard);
            $direct = "$cfn($o, $o.o->cls, {$a['argc']}, $av)";
            $call = "phpn_method_call($o, $n, $len, $cache, " . $this->scopeC() . ", {$a['argc']}, $av)";
            return "({ {$a['pre']}Value $o = $obj; Value *$av = {$a['argv']}; ($guard) ? $direct : $call; })";
        }
        if ($e->nullsafe) {
            return "({ {$a['pre']}Value $o = $obj; $o.t == T_NULL ? PHPN_NULL : ({ $npre$call; }); })";
        }
        return "({ {$a['pre']}Value $o = $obj; $npre$call; })";
    }

    /**
     * A method call `$recv->name()` that whole-program knowledge binds at compile time: the receiver's class is known
     * ($this in a method, a class-typed parameter the body never rebinds) and every compiled class the object can be
     * an instance of (that class and its subclasses that are not abstract) resolves the name to the same accessible
     * instance method — a private method of the calling class (it takes precedence), a final method, a method of a
     * final class, or one that no subclass overrides.
     * @return array{0: string, 1: ?string}|null [C function, guard (%o: the receiver; null: none needed)]
     */
    private function devirtualize(A\Expr $recv, string $lc): ?array
    {
        $sc = $this->scope->cls;
        if ($this->isThis($recv)) {
            if (!$this->scope->thisFixed || $sc === null || $this->scope->thisC === null) {
                return null;
            }
            $c = $sc;
            $nullable = false;
        } elseif ($recv instanceof A\Variable && isset($this->scope->paramClasses[$recv->name])) {
            $c = $this->scope->paramClasses[$recv->name];
            $nullable = true;
            $scopeGuard = $this->scope->paramGuard;
        } elseif ($recv instanceof A\PropFetch && !$this->lazyObjects && ($pc = $this->receiverClass($recv)) !== null
            && ($this->isThis($recv->obj) ? $this->scope->thisFixed : !$recv->obj instanceof A\PropFetch)) {
            // a property typed with a class (`?Node $left`): it holds null or an instance of that class
            $c = $pc;
            $nullable = true;
        } else {
            return null;
        }
        if ($c->isInterface() || $c->isTrait()) {
            return null;
        }
        $mi = $c->methods[$lc] ?? null;
        $guards = $nullable ? ['%o.t == T_OBJECT'] : [];
        if (isset($scopeGuard)) {
            $guards[] = $scopeGuard;
        }
        // the calling class's private method takes precedence over the receiver's (resolve_method in runtime/object.c)
        $own = $sc !== null ? ($sc->methods[$lc] ?? null) : null;
        if ($own !== null && $own['vis'] === A\Vis::PRIVATE && $own['decl'] === $sc && $c->isSubclassOf($sc)) {
            return $own['static'] || $own['abstract'] ? null : [$own['cfn'], $guards ? implode(' && ', $guards) : null];
        }
        if ($mi === null || $mi['static'] || !ClassInfo::canAccess($mi['vis'], $mi['decl'], $sc)) {
            return null;
        }
        if ($sc !== null && isset($sc->methods[$lc]) && $sc->methods[$lc]['vis'] === A\Vis::PRIVATE && $c->isSubclassOf($sc)) {
            return null; // a private method of a parent of the calling class: resolved at run time
        }
        $impl = null;
        foreach ($this->classes as $k) {
            if ($k !== $c && !$k->isSubclassOf($c)) {
                continue;
            }
            if ($k->isAbstract() || $k->isInterface() || $k->isTrait()) {
                continue;
            }
            $km = $k->methods[$lc] ?? null;
            if ($km === null || $km['static'] || $km['abstract'] || ($impl !== null && $km['cfn'] !== $impl['cfn'])) {
                return null;
            }
            $impl = $km;
        }
        if ($impl === null) {
            return null;
        }
        // a class declared by eval()'d code may extend a class here and override the method
        if (!($impl['final'] ?? false) && !($c->decl->flags & A\ClassDecl::FINAL)) {
            $guards[] = '!(%o.o->cls->flags & CLS_INTERP)';
        }
        return [$impl['cfn'], $guards ? implode(' && ', $guards) : null];
    }

    private function staticCall(A\StaticCall $e): string
    {
        // Closure::fromCallable($x)
        if (is_string($e->class) && strtolower(ltrim($e->class, '\\')) === 'closure' && strtolower($e->name) === 'fromcallable') {
            return 'phpn_closure_from_callable(' . $this->expr($e->args[0]->value) . ')';
        }
        // Closure::bind($closure, $newThis, $newScope = 'static')
        if (is_string($e->class) && strtolower(ltrim($e->class, '\\')) === 'closure' && strtolower($e->name) === 'bind'
            && count($e->args) >= 2 && count($e->args) <= 3 && !self::hasNamedArgs($e->args)) {
            $a = $this->callArgs($e->args);
            $t = $this->tmp();
            return "({ {$a['pre']}Value *$t = {$a['argv']}; phpn_closure_rebind({$t}[0], {$t}[1], "
                . (count($e->args) === 3 ? "{$t}[2], true" : 'PHPN_NULL, false') . '); })';
        }
        // parent::$prop::get() / parent::$prop::set($v) when the parent has no such hook: its plain property (the
        // runtime gives the backing value while this property's hook runs)
        if (is_string($e->class) && is_string($e->name) && str_starts_with($e->name, '$')
            && ($pi = $this->resolveClassName($e->class, $e)) !== null && !isset($pi->methods[strtolower($e->name)])) {
            [$prop, $kind] = explode('::', substr($e->name, 1), 2);
            if ($pi->findProp($prop, $this->scope->cls) === null) {
                $this->error("Undefined property {$pi->name()}::\$$prop", $e);
            }
            $n = $this->cStr($prop) . ', ' . strlen($prop);
            if ($kind === 'get') {
                return "phpn_prop_get_slow(this_, $n, NULL, " . $this->scopeC() . ')';
            }
            return "phpn_prop_assign(this_, $n, NULL, " . $this->scopeC() . ', ' . $this->copyExpr($e->args[0]->value) . ')';
        }
        $args = $e->args;
        $refPos = $this->methodRefPos(strtolower($e->name));
        $rm = null;
        if (is_string($e->class) && strtolower($e->class) !== 'static') {
            $ri = $this->resolveClassName($e->class, $e);
            $rm = $ri?->methods[strtolower($e->name)] ?? null;
            if ($rm !== null) {
                $args = $this->bindNamedArgs($args, $rm['node']->params, $ri->name() . '::' . $rm['name'], $e, false);
                $refPos = $this->methodNodeRefPos($rm['node']);
            }
        }
        if ($rm === null && self::hasNamedArgs($args)) {
            // static::m(), $cls::m(), or a method reached through __callStatic: bind by the methods it can reach
            $isStatic = is_string($e->class) && strtolower($e->class) === 'static';
            $sig = $isStatic ? $this->namedSignature(strtolower($e->name), $this->scope->cls) : null;
            if ($sig !== null) {
                $args = $this->bindNamedArgs($args, $sig, (string)$e->name, $e, false);
            } else {
                $r = $this->namedRuntimeArgs($args, [], strtolower($e->name), $e);
                if (is_string($e->class)) {
                    $info = $isStatic ? null : $this->resolveClassName($e->class, $e);
                    $cls = $info !== null ? '&' . $info->cname : $this->calledC($e);
                } else {
                    $cls = 'phpn_class_of_value(' . $this->expr($e->class) . ')';
                }
                $k = $this->tmp();
                return "({ PClass *$k = $cls; {$r['pre']}phpn_static_call_named($k, " . $this->cStr($e->name) . ', ' . strlen($e->name) . ', '
                    . $this->scopeC() . ', ' . $this->thisOrNull() . ", {$r['npos']}, {$r['av']}, {$r['nn']}, {$r['names']}, {$r['av']} + {$r['npos']}); })";
            }
        }
        $a = $this->callArgs($args, [], $refPos, true);
        $pre = $a['pre'];
        $argc = $a['argc'];
        $argv = $a['argv'];
        $name = $e->name;
        $rt = $a['n'] === null ? 'phpn_static_call_spread(' : 'phpn_static_call(';
        if (is_string($e->class)) {
            $lc = strtolower($e->class);
            $info = $this->resolveClassName($e->class, $e);
            if ($info !== null) {
                $mi = $info->methods[strtolower($name)] ?? null;
                if ($mi !== null && $a['n'] === null) {
                    // ...$assoc: string keys bound by the method's signature at run time
                    $ac = $this->tmp();
                    $pre .= "int {$ac}c = $argc; Value *{$ac}v = phpn_spread_bind(&{$info->cname}, " . $this->cStr($name) . ", &{$ac}c, $argv); ";
                    $argc = "{$ac}c";
                    $argv = "{$ac}v";
                }
                if ($mi !== null && !ClassInfo::canAccess($mi['vis'], $mi['decl'], $this->scope->cls) && isset($info->methods['__callstatic'])) {
                    $mi = null; // an inaccessible method goes to __callStatic (at run time)
                }
                if ($mi === null) {
                    if (isset($info->methods['__callstatic']) || isset($info->methods['__call'])) {
                        return self::wrap($pre, "$rt&{$info->cname}, " . $this->cStr($name) . ', ' . strlen($name)
                            . ', ' . $this->scopeC() . ', ' . $this->thisOrNull() . ", $argc, $argv)");
                    }
                    $this->error("Call to undefined method {$info->name()}::$name()", $e);
                }
                $this->checkMethodAccess($mi, $info, $e);
                if ($mi['abstract']) {
                    $this->error("Cannot call abstract method {$mi['decl']->name()}::{$mi['name']}()", $e);
                }
                if ($a['n'] !== null) {
                    $this->checkMethodArgs($mi, $a['n'], $e, "{$info->name()}::{$mi['name']}");
                }
                // self::/parent:: forward the static:: info; Name:: sets a new "called" class
                $forward = in_array($lc, ['self', 'parent'], true) && $this->scope->calledC !== null;
                $called = $forward ? $this->scope->calledC : '&' . $info->cname;
                if ($mi['static']) {
                    return self::wrap($pre, "{$mi['cfn']}(PHPN_NULL, $called, $argc, $argv)");
                }
                if ($this->scope->thisC === null) {
                    $this->error("Non-static method {$mi['decl']->name()}::{$mi['name']}() cannot be called statically", $e);
                }
                if ($this->scope->cls && $this->scope->cls->isSubclassOf($info)) {
                    $called = $this->scope->thisC . '.o->cls';
                    return self::wrap($pre, "{$mi['cfn']}({$this->scope->thisC}, $called, $argc, $argv)");
                }
                return self::wrap($pre, "phpn_static_call(&{$info->cname}, " . $this->cStr($name) . ', ' . strlen($name) . ', '
                    . $this->scopeC() . ", {$this->scope->thisC}, $argc, $argv)");
            }
            $cls = $this->calledC($e);
        } else {
            $cls = 'phpn_class_of_value(' . $this->expr($e->class) . ')';
        }
        if ($a['n'] !== null && $this->scope->scopeExprC === null && !$this->scope->dynScope) {
            // an inline cache keyed by the class (the scope is fixed here: not a closure, which can be rebound)
            return self::wrap($pre, "phpn_static_call_ic($cls, " . $this->cStr($name) . ', ' . strlen($name) . ', '
                . $this->newCache('PMethodCache') . ', ' . $this->scopeC() . ', ' . $this->thisOrNull() . ", $argc, $argv)");
        }
        return self::wrap($pre, "$rt$cls, " . $this->cStr($name) . ', ' . strlen($name) . ', ' . $this->scopeC()
            . ', ' . $this->thisOrNull() . ", $argc, $argv)");
    }

    /** Pointer to a static property (Value*): its storage (the box of a static property that is a reference) */
    /** $write: 0 read, 1 assignment, 2 other writes (++, [] =, by reference: "indirect" for set visibility) */
    /** the default value of a property of type float (not int): an int default is stored as a float, as in PHP */
    private static function floatDefault(?string $type, string $val): string
    {
        if ($type === null) {
            return $val;
        }
        $parts = array_map(fn ($t) => strtolower(trim($t, " ?()\\")), preg_split('/[|&]/', $type));
        if (!in_array('float', $parts, true) || in_array('int', $parts, true) || in_array('mixed', $parts, true)) {
            return $val;
        }
        return "({ Value d_ = $val; d_.t == T_INT ? phpn_float((double)d_.i) : d_; })";
    }

    /** $quiet: for isset() / ?? (an uninitialized typed property stays T_UNDEF) */
    private function staticPropPtr(A\StaticPropFetch $e, int $write = 0, bool $quiet = false): string
    {
        $p = $this->staticPropRaw($e, $write);
        if ($quiet) {
            return str_starts_with($p, '&') ? "phpn_pslot($p)" : $p;
        }
        if (str_starts_with($p, '&')) {
            $p = "phpn_pslot($p)";
            [, $type] = $this->staticPropInfo($e, true);
            $s = is_string($e->class) ? $this->resolveClassName($e->class, $e)?->statics[$e->name] ?? null : null;
            if ($write === 1 || $type === null || ($s['default'] ?? null) !== null) {
                return $p; // initialized, or written
            }
            return "phpn_static_init_chk($p)";
        }
        // a run-time lookup: reads and read-modify-writes of a typed static property need it initialized
        return $write === 1 ? $p : "phpn_static_init_chk($p)";
    }

    /** the slot of a static property itself (Value*), for `&Cls::$s` and `Cls::$s = &$x`: a reference is not followed */
    private function staticPropSlot(A\StaticPropFetch $e): string
    {
        return $this->staticPropRaw($e, 2, true);
    }

    /**
     * The PPropInfo* (C) of a typed static property, 'NULL' for an untyped one; with $withType, also its declared
     * type and the class that declares it ([info, type, decl]) when the class is known at compile time
     */
    private function staticPropInfo(A\StaticPropFetch $e, bool $withType = false): string|array
    {
        if (is_string($e->class)) {
            $info = $this->resolveClassName($e->class, $e);
            if ($info !== null) {
                $s = $info->statics[$e->name] ?? null;
                $c = ($s['type'] ?? null) !== null ? "&spi_{$s['cvar']}" : 'NULL';
                return $withType ? [$c, $s['type'] ?? null, $s['decl'] ?? null] : $c;
            }
            $c = 'phpn_static_info(' . $this->calledC($e) . ', ' . $this->cStr($e->name) . ')';
            return $withType ? [$c, null, null] : $c;
        }
        return $withType ? ['NULL', null, null] : 'NULL';
    }

    /** $slot: the slot itself (otherwise a run-time lookup gives the storage a reference points to) */
    private function staticPropRaw(A\StaticPropFetch $e, int $write = 0, bool $slot = false): string
    {
        $tail = $write ? ', ' . ($write === 1 ? 'true' : 'false') : '';
        $fn = $write ? 'phpn_static_prop_w' : 'phpn_static_prop';
        if ($slot) {
            [$fn, $tail] = ['phpn_static_prop_raw', ', true'];
        }
        if (is_string($e->class)) {
            $info = $this->resolveClassName($e->class, $e);
            if ($info !== null) {
                $s = $info->statics[$e->name] ?? $this->error("Access to undeclared static property {$info->name()}::\${$e->name}", $e);
                if (!ClassInfo::canAccess($s['vis'], $s['decl'], $this->scope->cls)) {
                    $this->error('Cannot access ' . A\Vis::name($s['vis']) . " property {$info->name()}::\${$e->name}", $e);
                }
                if ($write && !empty($s['setVis']) && !ClassInfo::canAccess($s['setVis'], $s['decl'], $this->scope->cls)) {
                    return "$fn(&{$info->cname}, " . $this->cStr($e->name) . ', ' . $this->scopeC() . "$tail)";
                }
                return '&' . $s['cvar'];
            }
            $cls = $this->calledC($e);
        } else {
            $cls = 'phpn_class_of_value(' . $this->expr($e->class) . ')';
        }
        return "$fn($cls, " . $this->cStr($e->name) . ', ' . $this->scopeC() . "$tail)";
    }

    private function classConstFetch(A\ClassConstFetch $e): string
    {
        $isClass = strtolower($e->name) === 'class';
        if (is_string($e->class)) {
            $lcName = strtolower(ltrim($e->class, '\\'));
            if ($isClass && !in_array($lcName, ['self', 'parent', 'static'], true)) {
                return $this->strConst(ltrim($e->class, '\\')); // Foo::class is the resolved name as written, the class need not exist
            }
            $info = $this->resolveClassName($e->class, $e);
            if ($info === null) {
                $called = $this->calledC($e);
                return $isClass ? "phpn_class_name($called)" : "phpn_class_const($called, " . $this->cStr($e->name) . ')';
            }
            if ($isClass) {
                return $this->strConst($info->name());
            }
            $k = $info->consts[$e->name] ?? $this->error("Undefined constant {$info->name()}::{$e->name}", $e);
            if (!ClassInfo::canAccess($k['vis'], $k['decl'], $this->scope->cls)) {
                $this->error('Cannot access ' . A\Vis::name($k['vis']) . " constant {$info->name()}::{$e->name}", $e);
            }
            $node = $k['node'] ?? null;
            if ($node instanceof A\ClassConst && ($msg = $this->deprecatedMsg($node->attrs, "Constant {$k['decl']->name()}::{$e->name}")) !== null) {
                return '({ phpn_user_deprecated(' . $this->cStr($msg) . "); {$k['getter']}(); })";
            }
            return $k['getter'] . '()';
        }
        $v = $this->expr($e->class);
        if ($isClass) {
            return "phpn_object_class_name($v)"; // $obj::class (a Closure value too)
        }
        return "phpn_class_const(phpn_class_of_value($v), " . $this->cStr($e->name) . ')';
    }

    /** Foo::{$name} and $obj::{$name} */
    private function dynClassConstFetch(A\DynClassConstFetch $e): string
    {
        if (is_string($e->class)) {
            $lc = strtolower(ltrim($e->class, '\\'));
            if (in_array($lc, ['self', 'parent', 'static'], true) && $this->scope->cls === null && $this->scope->dynScope) {
                // a closure created outside a class: the class it is bound to
                $cls = match ($lc) {
                    'self' => 'phpn_dyn_scope_class(self_->scope, 0)',
                    'parent' => 'phpn_dyn_scope_class(self_->scope, 1)',
                    default => 'phpn_closure_called(self_)',
                };
            } elseif (in_array($lc, ['self', 'parent', 'static'], true)) {
                $info = $this->resolveClassName($e->class, $e);
                $cls = $info !== null ? '&' . $info->cname : $this->calledC($e);
            } else {
                $cls = 'phpn_class_of_value(' . $this->strConst(ltrim($e->class, '\\')) . ')';
            }
        } else {
            $cls = 'phpn_class_of_value(' . $this->expr($e->class) . ')';
        }
        $c = $this->tmp();
        return "({ PClass *$c = $cls; phpn_class_const_dyn($c, " . $this->expr($e->name) . '); })';
    }

    /** C boolean expression for instanceof */
    private function instanceofCond(A\Instanceof_ $e): string
    {
        $v = $this->expr($e->expr);
        if (is_string($e->class)) {
            $lc = strtolower(ltrim($e->class, '\\'));
            if (in_array($lc, ['self', 'static', 'parent'], true)) {
                $info = $this->resolveClassName($e->class, $e);
                $cls = $info ? '&' . $info->cname : $this->calledC($e);
                return "phpn_instanceof($v, $cls)";
            }
            if ($lc === 'closure' && !isset($this->classes[$lc])) {
                $t = $this->tmp();
                return "({ Value $t = $v; $t.t == T_CLOSURE; })"; // closures are values, not objects of a declared class
            }
            if (!isset($this->classes[$lc]) && ($this->lateNames || $this->lateClasses)) {
                // a class eval()'d code may declare: looked up when the code runs (false while there is none)
                $t = $this->tmp();
                $c = $this->tmp();
                $n = ltrim($e->class, '\\');
                return "({ Value $t = $v; PClass *$c = phpn_class_find(" . $this->cStr($n) . ', ' . strlen($n)
                    . "); $t.t == T_OBJECT && $c && phpn_instanceof_cls($t.o->cls, $c); })";
            }
            if (!isset($this->classes[$lc])) {
                return "((void)$v, false)"; // unknown class: PHP does not error, false
            }
            return "phpn_instanceof($v, &{$this->classes[$lc]->cname})";
        }
        $t = $this->tmp();
        $k = $this->tmp();
        return "({ Value $t = $v; Value $k = " . $this->expr($e->class) . "; phpn_instanceof_value($t, $k); })";
    }

    private function magicConst(A\MagicConst $e): string
    {
        $cls = $this->scope->cls?->name() ?? '';
        $fn = match ($this->scope->kind) {
            'closure' => $this->scope->closureName ?? '{closure}',
            'main', 'classinit' => '',
            default => $this->scope->display,
        };
        return match ($e->name) {
            '__class__' => $this->strConst($cls),
            '__function__' => $this->strConst($fn),
            '__method__' => $this->strConst($cls !== '' && $this->scope->kind === 'method' ? "$cls::$fn" : $fn),
        };
    }

    /* ======================= try / catch / finally ======================= */

    private function genTry(A\Try_ $t): void
    {
        $n = ++$this->tmpN;
        $tr = "tr$n";
        $ex = "ex$n";
        $this->emit('{');
        $this->indent++;
        $this->emit("PTry $tr; PHPN_TRY($tr);");
        $this->emit("if (PHPN_SETJMP($tr.jb) == 0) {");
        $this->tryStack[] = ['pop' => "phpn_try_top = $tr.prev;", 'finally' => $t->finally, 'loops' => count($this->loops)];
        $this->body($t->body);
        if ($this->programHasDestructor()) {
            // a destructor that a statement of the block made due (a dropped temporary) runs inside the try, as in PHP
            $this->emit('    ' . $this->dtorPoint());
        }
        array_pop($this->tryStack);
        $this->emit("    phpn_try_top = $tr.prev;");
        $this->emit('} else {');
        $this->indent++;
        $this->emit("phpn_try_top = $tr.prev;");
        $this->emit("Value $ex = phpn_exception;");
        $savedLive = $this->liveTemps;
        $this->liveTemps[] = "(uintptr_t)$ex.p";
        $first = true;
        foreach ($t->catches as $i => $catch) {
            $conds = [];
            foreach ($catch->types as $type) {
                $lc = strtolower(ltrim($type, '\\'));
                if (isset($this->classes[$lc])) {
                    $conds[] = "phpn_instanceof($ex, &{$this->classes[$lc]->cname})";
                }
            }
            $cond = $conds ? implode(' || ', $conds) : 'false';
            $this->emit(($first ? 'if (' : '} else if (') . "$cond) {");
            $first = false;
            $this->indent++;
            if ($catch->var !== null) {
                $this->emit($this->assignTo(new A\Variable($catch->var), $ex) . ';');
            }
            if ($t->finally !== null) {
                $tr2 = "tr{$n}_$i";
                $ex2 = "ex{$n}_$i";
                $this->emit("PTry $tr2; PHPN_TRY($tr2);");
                $this->emit("if (PHPN_SETJMP($tr2.jb) == 0) {");
                $this->tryStack[] = ['pop' => "phpn_try_top = $tr2.prev;", 'finally' => $t->finally, 'loops' => count($this->loops)];
                $this->body($catch->body);
                array_pop($this->tryStack);
                $this->emit("    phpn_try_top = $tr2.prev;");
                $this->emit('} else {');
                $this->emit("    phpn_try_top = $tr2.prev;");
                $this->emit("    Value $ex2 = phpn_exception;");
                $this->liveTemps[] = "(uintptr_t)$ex2.p";
                $this->body($t->finally);
                array_pop($this->liveTemps);
                $this->emit("    phpn_throw($ex2);");
                $this->emit('}');
            } else {
                $this->stmts($catch->body);
            }
            $this->indent--;
        }
        $this->emit($first ? '{' : '} else {');
        if ($t->finally !== null) {
            $this->body($t->finally);
        }
        $this->emit("    phpn_throw($ex);");
        $this->liveTemps = $savedLive;
        $this->emit('}');
        $this->indent--;
        $this->emit('}');
        if ($t->finally !== null) {
            $this->stmts($t->finally);
        }
        $this->indent--;
        $this->emit('}');
    }

    /** when return/break/continue leaves try blocks: pop the handler and run finally */
    private function unwindTry(int $toLoops = -1): void
    {
        $stack = $this->tryStack;
        for ($i = count($stack) - 1; $i >= 0; $i--) {
            $entry = $stack[$i];
            if ($toLoops >= 0 && $entry['loops'] <= $toLoops) {
                break;
            }
            $this->emit($entry['pop']);
            if ($entry['finally'] !== null) {
                $this->tryStack = array_slice($stack, 0, $i);
                $this->stmts($entry['finally']);
            }
        }
        $this->tryStack = $stack;
    }

    /* ======================= traits ======================= */

    /** Collect trait members (including nested traits) */
    private function traitMembers(ClassInfo $t, array $stack): array
    {
        if (!($t->decl->flags & A\ClassDecl::TRAIT)) {
            $this->error("{$t->name()} cannot be used as a trait - it is not a trait", $t->decl);
        }
        $methods = [];
        $props = [];
        $consts = [];
        foreach ($t->decl->traits as $inner) {
            $it = $this->classes[strtolower($inner)] ?? $this->error("Trait \"$inner\" not found", $t->decl);
            $m = $this->traitMembers($it, $stack);
            $methods += $m['methods'];
            $props = array_merge($props, $m['props']);
            $consts = array_merge($consts, $m['consts']);
        }
        foreach ($t->decl->methods as $md) {
            $md->traitName ??= $t->name();
            $methods[strtolower($md->name)] = $md;
        }
        foreach ($t->decl->props as $p) {
            $props[] = $p;
        }
        foreach ($t->decl->consts as $k) {
            $consts[] = $k;
        }
        return ['methods' => $methods, 'props' => $props, 'consts' => $consts];
    }

    /** an interface of $c declares property $name (an #[\Override] property may implement it) */
    private function ifaceHasProp(ClassInfo $c, string $name): bool
    {
        foreach ($c->allIfaces as $i) {
            foreach ($i->decl->props as $ip) {
                if ($ip->name === $name) {
                    return true;
                }
            }
        }
        return false;
    }

    private function applyTraits(ClassInfo $c, array $stack): void
    {
        $d = $c->decl;
        $excluded = [];
        foreach ($d->traitRules as $r) {
            if ($r[0] === 'insteadof') {
                foreach ($r[3] as $ex) {
                    $excluded[strtolower($ex) . '|' . strtolower($r[2])] = true;
                }
            }
        }
        $ownMethods = [];
        foreach ($d->methods as $md) {
            $ownMethods[strtolower($md->name)] = true;
        }
        $ownProps = []; // name => [PropDecl, the class or trait that declares it]
        foreach ($d->props as $p) {
            $ownProps[$p->name] = [$p, $d->name];
        }
        $collected = []; // lc => [MethodDecl, trait lc]
        $perTrait = [];
        foreach ($d->traits as $tn) {
            $t = $this->classes[strtolower($tn)] ?? $this->error("Trait \"$tn\" not found", $d);
            $mem = $this->traitMembers($t, $stack);
            $perTrait[$t->lc()] = $mem;
            foreach ($mem['methods'] as $lc => $md) {
                if (isset($excluded[$t->lc() . '|' . $lc])) {
                    continue;
                }
                if (isset($collected[$lc]) && !isset($ownMethods[$lc]) && !$md->abstract && !$collected[$lc][0]->abstract) {
                    $this->error("Trait method {$t->name()}::{$md->name} has not been applied as {$d->name}::{$md->name}, because of collision with "
                        . $this->classes[$collected[$lc][1]]->name() . "::{$md->name}", $d);
                }
                if (!isset($collected[$lc]) || $collected[$lc][0]->abstract) {
                    $collected[$lc] = [$md, $t->lc()];
                }
            }
            foreach ($mem['props'] as $p) {
                if (!isset($ownProps[$p->name])) {
                    if ($d->flags & A\ClassDecl::ENUM) {
                        $this->error("Enum {$d->name} cannot include properties", $d);
                    }
                    $ownProps[$p->name] = [$p, $t->name()];
                    $d->props[] = clone $p;
                } elseif (!$this->propsCompatible($ownProps[$p->name][0], $p, $c)) {
                    $this->error("{$ownProps[$p->name][1]} and {$t->name()} define the same property (\${$p->name}) in the composition of "
                        . "{$d->name}. However, the definition differs and is considered incompatible. Class was composed", $d);
                }
            }
            foreach ($mem['consts'] as $k) {
                $d->consts[] = clone $k;
            }
        }
        foreach ($d->traitRules as $r) {
            if ($r[0] !== 'as') {
                continue;
            }
            [, $trait, $method, $alias, $vis] = $r;
            $lc = strtolower($method);
            $src = null;
            foreach ($perTrait as $tlc => $mem) {
                if (($trait === null || strtolower($trait) === $tlc) && isset($mem['methods'][$lc])) {
                    $src = $mem['methods'][$lc];
                    break;
                }
            }
            if ($src === null) {
                $this->error("An alias was defined for $method but this method does not exist", $d);
            }
            $copy = clone $src;
            if ($vis !== null) {
                $copy->vis = $vis;
            }
            if ($alias !== null) {
                $copy->name = $alias;
                $collected[strtolower($alias)] = [$copy, ''];
            } elseif (isset($collected[$lc])) {
                $collected[$lc] = [$copy, $collected[$lc][1]];
            }
        }
        foreach ($collected as $lc => [$md, $_]) {
            if (isset($ownMethods[$lc])) {
                if ($md->abstract) {
                    $c->traitAbstract[$lc] = true; // #[\Override] on the class's method: it implements this one
                }
                continue;
            }
            // an abstract trait method must not override a concrete method from the parent class
            if ($md->abstract && isset($c->methods[$lc]) && !$c->methods[$lc]['abstract']) {
                continue;
            }
            $copy = clone $md;
            $copy->fileIdx = $md->fileIdx;
            $d->methods[] = $copy;
        }
    }

    /**
     * do_inherit_constant_check(): the class's own constants (and enum cases) against those of the parent, then of each
     * interface it names: a final constant cannot be overridden, a constant inherited from two places is ambiguous, and
     * an overriding constant cannot be less visible.
     */
    private function checkConstInheritance(ClassInfo $c): void
    {
        $d = $c->decl;
        $kind = fn (ClassInfo $x) => $x->isInterface() ? 'interface' : (($x->decl->flags & A\ClassDecl::ENUM) ? 'enum'
            : (($x->decl->flags & A\ClassDecl::TRAIT) ? 'trait' : 'class'));
        $table = [];
        foreach ($c->consts as $n => $k) {
            if ($k['decl'] === $c) {
                $table[$n] = $k; // enum cases
            }
        }
        foreach ($d->consts as $k) {
            if ($k->final && $k->vis === A\Vis::PRIVATE) {
                $this->error("Private constant {$d->name}::{$k->name} cannot be final as it is not visible to other classes", $k);
            }
            $table[$k->name] = ['decl' => $c, 'node' => $k, 'vis' => $k->vis];
        }
        $inherit = function (string $n, array $pk) use (&$table, $c, $d, $kind): void {
            $ck = $table[$n] ?? null;
            if ($ck === null) {
                if ($pk['vis'] !== A\Vis::PRIVATE) {
                    $table[$n] = $pk;
                }
                return;
            }
            if ($pk['decl'] !== $ck['decl'] && !empty($pk['node']->final)) {
                $this->error("{$ck['decl']->name()}::$n cannot override final constant {$pk['decl']->name()}::$n", $d);
            }
            if ($ck['decl'] !== $pk['decl'] && $ck['decl'] !== $c) {
                $this->error(ucfirst($kind($c)) . " {$d->name} inherits both {$ck['decl']->name()}::$n and {$pk['decl']->name()}::$n,"
                    . ' which is ambiguous', $d);
            }
            if ($ck['vis'] > $pk['vis']) {
                $this->error("Access level to {$d->name}::$n must be " . A\Vis::name($pk['vis']) . " (as in {$kind($pk['decl'])} "
                    . "{$pk['decl']->name()})" . ($pk['vis'] === A\Vis::PUBLIC ? '' : ' or weaker'), $d);
            }
        };
        if ($c->parent !== null) {
            foreach ($c->parent->consts as $n => $pk) {
                $inherit($n, $pk);
            }
        }
        foreach ($d->interfaces as $iname) {
            $i = $this->classes[strtolower($iname)] ?? null;
            foreach ($i?->consts ?? [] as $n => $pk) {
                $inherit($n, $pk);
            }
        }
    }

    /** the interfaces only some classes may implement: Throwable (zend_implement_throwable), UnitEnum and BackedEnum */
    private function checkSpecialInterfaces(ClassInfo $c): void
    {
        $d = $c->decl;
        $enum = ($d->flags & A\ClassDecl::ENUM) !== 0;
        if (isset($c->allIfaces['throwable'])) {
            $root = $c;
            while ($root->parent !== null) {
                $root = $root->parent;
            }
            if (!in_array($root->lc(), ['exception', 'error'], true)) {
                $this->error(($enum ? "Enum {$d->name} cannot implement interface Throwable"
                    : (($d->flags & A\ClassDecl::TRAIT) ? 'Trait' : 'Class') . " {$d->name} cannot implement interface Throwable, extend Exception or Error instead"), $d);
            }
        }
        if (!($d->flags & (A\ClassDecl::INTERFACE | A\ClassDecl::TRAIT))) {
            if (isset($c->allIfaces['iterator'], $c->allIfaces['iteratoraggregate'])) {
                $this->error("Class {$d->name} cannot implement both Iterator and IteratorAggregate at the same time", $d);
            }
            if (isset($c->allIfaces['traversable']) && !isset($c->allIfaces['iterator']) && !isset($c->allIfaces['iteratoraggregate'])
                && !($d->flags & A\ClassDecl::ABSTRACT)) { // an abstract class may leave the choice to its subclasses
                $this->error(($enum ? 'Enum' : 'Class') . " {$d->name} must implement interface Traversable as part of either Iterator or IteratorAggregate", $d);
            }
        }
        if (!$enum && isset($c->allIfaces['unitenum'])) {
            $this->error("Non-enum class {$d->name} cannot implement interface UnitEnum", $d);
        }
        if ($enum && $d->enumType === null && isset($c->allIfaces['backedenum'])) {
            $this->error("Non-backed enum {$d->name} cannot implement interface BackedEnum", $d);
        }
    }

    /* ======================= magic methods ======================= */

    /**
     * zend_check_magic_method_implementation(): the signature rules of the magic methods a class declares, checked when
     * the method is compiled (compile errors; a magic method that is not public is a compile-time warning, and a
     * nullable __debugInfo() return type a deprecation: both go to $found as [fileIdx, line, level, message]).
     */
    private function checkMagicMethods(A\ClassDecl $d, array &$found): void
    {
        $cn = str_contains($d->name, "\0") ? strstr($d->name, "\0", true) : $d->name;
        foreach ($d->methods as $m) {
            $lc = strtolower($m->name);
            if ($m->hookProp !== null || !str_starts_with($lc, '__')) {
                continue;
            }
            $name = "$cn::{$m->name}";
            $args = function (int $n) use ($m, $name): void {
                $num = count(array_filter($m->params, fn ($p) => !$p->variadic));
                if ($num !== $n) {
                    $this->error("Method $name() " . match ($n) {
                        0 => 'cannot take arguments', 1 => 'must take exactly 1 argument', default => "must take exactly $n arguments",
                    }, $m);
                }
                foreach ($m->params as $p) {
                    if ($p->byRef) {
                        $this->error("Method $name() cannot take arguments by reference", $m);
                    }
                }
            };
            $nonStatic = function () use ($m, $name): void {
                if ($m->static) {
                    $this->error("Method $name() cannot be static", $m);
                }
            };
            $static = function () use ($m, $name): void {
                if (!$m->static) {
                    $this->error("Method $name() must be static", $m);
                }
            };
            $public = function () use ($m, $name, &$found): void {
                if ($m->vis !== A\Vis::PUBLIC) {
                    $found[] = [$m->fileIdx, $m->line, 2, "The magic method $name() must have public visibility"];
                }
            };
            $argType = function (int $i, string $want) use ($m, $name): void {
                $t = $m->params[$i]->type ?? null;
                if ($t !== null && !array_intersect(self::magicTypeParts($t), [$want, 'mixed'])) {
                    $this->error("$name(): Parameter #" . ($i + 1) . " (\${$m->params[$i]->name}) must be of type $want when declared", $m);
                }
            };
            $retType = function (array $allowed, string $shown) use ($m, $name): void {
                if ($allowed === ['void'] && isset($m->attrs['nodiscard'])) {
                    $this->error("Method $name cannot be #[\\NoDiscard]", $m);
                }
                if ($m->returnType === null) {
                    return;
                }
                $parts = self::magicTypeParts($m->returnType);
                if (in_array('never', $parts, true)) {
                    return;
                }
                $scalar = ['null', 'bool', 'true', 'false', 'int', 'float', 'string', 'array', 'object', 'void', 'mixed', 'iterable', 'callable'];
                $complex = false;
                foreach ($parts as $p) {
                    if ($p === 'iterable') { // array|Traversable
                        $complex = true;
                        $p = 'array';
                    } elseif (!in_array($p, $scalar, true)) {
                        $complex = true; // a class type (static and self included)
                        continue;
                    }
                    $ok = in_array($p, $allowed, true) || (($p === 'true' || $p === 'false') && in_array('bool', $allowed, true));
                    if (!$ok) {
                        $this->error("$name(): Return type must be $shown when declared", $m);
                    }
                }
                if ($complex && $allowed !== ['object']) {
                    $this->error("$name(): Return type must be $shown when declared", $m);
                }
            };
            $noReturnType = function () use ($m, $name): void {
                if ($m->returnType !== null) {
                    $this->error("Method $name() cannot declare a return type", $m);
                }
                if (isset($m->attrs['nodiscard'])) {
                    $this->error("Method $name cannot be #[\\NoDiscard]", $m);
                }
            };
            switch ($lc) {
                case '__construct':
                    $nonStatic();
                    $noReturnType();
                    break;
                case '__destruct':
                    $args(0);
                    $nonStatic();
                    $noReturnType();
                    break;
                case '__clone':
                    $args(0);
                    $nonStatic();
                    $retType(['void'], 'void');
                    break;
                case '__get':
                    $args(1);
                    $nonStatic();
                    $public();
                    $argType(0, 'string');
                    break;
                case '__set':
                case '__unset':
                case '__isset':
                    $args($lc === '__set' ? 2 : 1);
                    $nonStatic();
                    $public();
                    $argType(0, 'string');
                    $lc === '__isset' ? $retType(['bool'], 'bool') : $retType(['void'], 'void');
                    break;
                case '__call':
                case '__callstatic':
                    $args(2);
                    $lc === '__call' ? $nonStatic() : $static();
                    $public();
                    $argType(0, 'string');
                    $argType(1, 'array');
                    break;
                case '__tostring':
                    $args(0);
                    $nonStatic();
                    $public();
                    $retType(['string'], 'string');
                    break;
                case '__debuginfo':
                    $args(0);
                    $nonStatic();
                    $public();
                    $retType(['array', 'null'], '?array');
                    if ($m->returnType !== null && in_array('null', self::magicTypeParts($m->returnType), true)) {
                        $found[] = [$m->fileIdx, $m->line, 8192, "Returning null from $cn::__debugInfo() is deprecated, make the return type"
                            . ' non-nullable and return an empty array instead'];
                    }
                    break;
                case '__serialize':
                case '__sleep':
                    $args(0);
                    $nonStatic();
                    $public();
                    $retType(['array'], 'array');
                    break;
                case '__unserialize':
                    $args(1);
                    $nonStatic();
                    $public();
                    $argType(0, 'array');
                    $retType(['void'], 'void');
                    break;
                case '__set_state':
                    $args(1);
                    $static();
                    $public();
                    $argType(0, 'array');
                    $retType(['object'], 'object');
                    break;
                case '__invoke':
                    $nonStatic();
                    $public();
                    break;
                case '__wakeup':
                    $args(0);
                    $nonStatic();
                    $public();
                    $retType(['void'], 'void');
                    break;
            }
        }
    }

    /** the parts of a type declaration, lowercase, without the leading ? (which adds null) */
    private static function magicTypeParts(string $t): array
    {
        $t = strtolower(trim($t));
        $parts = [];
        if (str_starts_with($t, '?')) {
            $parts[] = 'null';
            $t = substr($t, 1);
        }
        foreach (preg_split('/[|&()]/', $t) as $p) {
            if (($p = ltrim(trim($p), '\\')) !== '') {
                $parts[] = $p;
            }
        }
        return $parts;
    }

    /* ======================= enums ======================= */

    private function prepareEnum(ClassInfo $c): void
    {
        $d = $c->decl;
        if ($d->props) {
            $this->error("Enum {$d->name} cannot include properties", $d->props[0]);
        }
        $d->interfaces[] = 'UnitEnum';
        if ($d->enumType !== null) {
            $d->interfaces[] = 'BackedEnum';
        }
        $name = new A\PropDecl('name', null, A\Vis::PUBLIC, false, true, 'string');
        $d->props[] = $name;
        if ($d->enumType !== null) {
            $d->props[] = new A\PropDecl('value', null, A\Vis::PUBLIC, false, true, $d->enumType);
        }
        $seen = [];
        foreach ($d->cases as [$cname, $cval, $line]) {
            if ($d->enumType !== null && $cval === null) {
                $this->error("Case $cname of backed enum {$d->name} must have a value", $d);
            }
            if ($d->enumType === null && $cval !== null) {
                $this->error("Case $cname of non-backed enum {$d->name} must not have a value", $d);
            }
            if ($cval instanceof A\IntLit || $cval instanceof A\StrLit) {
                if ($d->enumType === 'int' && !($cval instanceof A\IntLit)) {
                    $this->error("Enum case type string does not match enum backing type int", $d);
                }
                if ($d->enumType === 'string' && !($cval instanceof A\StrLit)) {
                    $this->error("Enum case type int does not match enum backing type string", $d);
                }
                $key = var_export($cval->value, true);
                if (isset($seen[$key])) {
                    $this->error("Duplicate value in enum {$d->name} for cases {$seen[$key]} and $cname", $d);
                }
                $seen[$key] = $cname;
            }
            $node = new A\ClassConst($cname, $cval ?? new A\NullLit(), A\Vis::PUBLIC);
            $node->line = $line;
            $c->consts[$cname] = ['decl' => $c, 'node' => $node, 'vis' => A\Vis::PUBLIC, 'case' => [$cname, $cval],
                'getter' => 'cc_' . self::mangle($d->name) . '_' . self::mangle($cname)];
        }
        // automatic static methods (zend_enum_register_funcs(): an own method of that name is a redeclaration)
        foreach ($d->methods as $md) {
            $lcm = strtolower($md->name);
            if ($lcm === 'cases' || ($d->enumType !== null && ($lcm === 'from' || $lcm === 'tryfrom'))) {
                $this->error("Cannot redeclare {$d->name}::$lcm()", $md);
            }
        }
        $mk = function (string $mname, array $params) use ($c, $d): void {
            $md = new A\MethodDecl($mname, $params, [], A\Vis::PUBLIC, true, false, false);
            $c->methods[strtolower($mname)] = ['name' => $mname, 'vis' => A\Vis::PUBLIC, 'decl' => $c, 'static' => true,
                'abstract' => false, 'final' => false, 'node' => $md,
                'cfn' => 'me_' . self::mangle($d->name) . '_' . strtolower($mname)];
        };
        $mk('cases', []);
        if ($d->enumType !== null) {
            $mk('from', [new A\Param('value')]);
            $mk('tryFrom', [new A\Param('value')]);
        }
    }

    private function genEnumCaseGetter(ClassInfo $c, string $g, array $case): void
    {
        [$cname, $cval] = $case;
        $val = $cval !== null ? $this->withClassScope($c, fn () => $this->constExpr($cval)) : null;
        $this->protos[] = "static Value $g(void);";
        $this->staticDecls["{$g}_v"] = "static Value {$g}_v;\nstatic bool {$g}_i;";
        $this->gcRoots[] = "{$g}_v";
        $set = "{$g}_v.o->props[0] = " . $this->strConst($cname) . ';';
        if ($val !== null) {
            $set .= " {$g}_v.o->props[1] = $val;";
        }
        $this->defs[] = "static Value $g(void) {\n    if (!{$g}_i) { {$g}_i = true; {$g}_v = phpn_enum_case_new(&{$c->cname}); $set }\n"
            . "    return {$g}_v;\n}\n";
    }

    private function genEnumMethods(ClassInfo $c): void
    {
        $d = $c->decl;
        $m = self::mangle($d->name);
        $getters = [];
        foreach ($c->consts as $k) {
            if (isset($k['case']) && $k['decl'] === $c) {
                $getters[] = $k['getter'];
            }
        }
        $sig = fn ($n) => "static Value me_{$m}_$n(Value this_, PClass *called_, int argc, Value *argv)";
        $this->protos[] = $sig('cases') . ';';
        $body = "    (void)this_; (void)called_; (void)argc; (void)argv;\n    Value r = phpn_arr(" . max(1, count($getters)) . ");\n";
        foreach ($getters as $g) {
            $body .= "    phpn_arr_push(r.a, $g());\n";
        }
        $this->defs[] = $sig('cases') . " {\n$body    return r;\n}\n";
        if ($d->enumType === null) {
            return;
        }
        $isInt = $d->enumType === 'int' ? 'true' : 'false';
        foreach (['from' => false, 'tryfrom' => true] as $n => $try) {
            $this->protos[] = $sig($n) . ';';
            $b = "    (void)this_; (void)called_;\n    phpn_bargc_check(" . $this->cStr($d->name . '::' . ($try ? 'tryFrom' : 'from')) . ", argc, 1, 1);\n"
                . "    Value v = phpn_enum_arg(argv[0], $isInt, " . $this->cStr($d->name . '::' . ($try ? 'tryFrom' : 'from')) . ");\n";
            foreach ($getters as $g) {
                $b .= "    if (phpn_strict_eq(v, $g().o->props[1])) return $g();\n";
            }
            $b .= $try ? "    return PHPN_NULL;\n" : "    phpn_enum_from_fail(v, " . $this->cStr($d->name) . ");\n";
            $this->defs[] = $sig($n) . " {\n$b}\n";
        }
    }

    /* ======================= generators ======================= */

    private static function containsYield(mixed $node): bool
    {
        if (is_array($node)) {
            foreach ($node as $n) {
                if (self::containsYield($n)) {
                    return true;
                }
            }
            return false;
        }
        if ($node instanceof A\Yield_ || $node instanceof A\YieldFrom) {
            return true;
        }
        if (!$node instanceof A\Node || $node instanceof A\Closure || $node instanceof A\FunctionDecl || $node instanceof A\ClassDecl) {
            return false;
        }
        foreach (get_object_vars($node) as $k => $v) {
            if ((is_array($v) || $v instanceof A\Node) && self::containsYield($v)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Generator body: a separate C function that runs on its own stack.
     * @param A\Param[] $params
     */
    private function genGeneratorBody(string $gbName, array $params, array $body, ?ClassInfo $cls, bool $hasThis, bool $hasCalled,
                                      array $captures, string $display, ?string $where = null, ?string $closureName = null,
                                      bool $byRef = false): void
    {
        $saved = [$this->scope, $this->out, $this->indent, $this->loops, $this->tryStack, $this->includeStack, $this->liveTemps];
        $this->liveTemps = [];
        $this->scope = new Scope('func', $display);
        $this->scope->where = $where;
        $this->scope->closureName = $closureName;
        $this->scope->cls = $cls;
        $this->scope->thisC = $hasThis ? 'g_->this_' : null;
        $this->scope->thisFixed = $hasThis && $closureName === null;
        $this->scope->calledC = $hasCalled ? 'g_->called' : null;
        $this->scope->isGenerator = true;
        $this->scope->genByRef = $byRef;
        $this->loops = [];
        $this->tryStack = [];
        $this->includeStack = [];
        $this->out = [];
        $this->indent = 1;
        $names = [];
        foreach ($params as $i => $p) {
            $names[] = $p->name;
            if ($p->byRef && !$p->variadic) { // phpn_mkref() of the caller's storage (genFunction)
                $this->emit('Value *' . $this->bindRefParam($p->name) . " = g_->argv[$i].t == T_REF ? g_->argv[$i].p : &g_->argv[$i];");
                continue;
            }
            $this->emit('Value ' . $this->bindLocal($p->name) . " = g_->argv[$i];");
        }
        foreach ($captures as $i => $n) {
            $names[] = $n;
            if (isset($this->closureByRef[$n])) {
                $this->emit('Value *' . $this->bindRefParam($n) . " = (Value *)(intptr_t)g_->closure->cap[$i].i;");
            } else {
                $this->emit('Value ' . $this->bindLocal($n) . " = phpn_copy(g_->closure->cap[$i]);");
            }
        }
        // function &gen(): the variables it yields are boxed (the consumer's foreach binds to them)
        $this->yieldRefs = $byRef;
        try {
            $locals = $this->bindFunctionScope($body, $display . '#gen', $names);
        } finally {
            $this->yieldRefs = false;
        }
        foreach ($locals as $l) {
            $this->emit($this->declLine($l));
        }
        $this->escapeIfTry($body, []);
        $this->stmts($body);
        $this->emit('return PHPN_NULL;');
        $sig = "static Value $gbName(PGen *g_)";
        $this->protos[] = "$sig;";
        $this->defs[] = "$sig {\n" . implode("\n", $this->out) . "\n}\n";
        [$this->scope, $this->out, $this->indent, $this->loops, $this->tryStack, $this->includeStack, $this->liveTemps] = $saved;
    }

    private function yieldExpr(A\Expr $e): string
    {
        if (!$this->scope->isGenerator) {
            $this->error('The "yield" expression can only be used inside a function', $e);
        }
        if ($e instanceof A\YieldFrom) {
            if ($this->scope->genByRef) {
                $this->error('Cannot use "yield from" inside a by-reference generator', $e);
            }
            return 'phpn_gen_yield_from(g_, ' . $this->expr($e->expr) . ')';
        }
        if ($this->scope->genByRef && $e->value !== null) {
            // function &gen(): a reference to the storage the operand names (the consumer's foreach binds to it)
            $v = $e->value;
            if (($v instanceof A\Variable && $v->name !== 'this') || ($v instanceof A\PropFetch && !$v->nullsafe)
                || $v instanceof A\StaticPropFetch || ($v instanceof A\Index && self::refableArg($v))) {
                $val = 'phpn_mkref(' . $this->refSourcePtr($v, $e) . ')';
            } elseif (self::isCallExpr($v) && !($v instanceof A\Call && !($this->functions[strtolower(ltrim($v->name, '\\'))] ?? null)?->byRefReturn)) {
                // yield f(): the storage a function that returns by reference returned
                $t = $this->tmp();
                $val = "({ Value $t = " . $this->expr($v) . "; Value *{$t}p = phpn_retref_match($t, phpn_depth); if (!{$t}p) { "
                    . 'phpn_error(8, "Only variable references should be yielded by reference"); '
                    . "{$t}p = phpn_retref_box(phpn_copy($t)); } phpn_mkref({$t}p); })";
            } else {
                $t = $this->tmp();
                $val = "({ Value $t = " . $this->copyExpr($v) . '; phpn_error(8, "Only variable references should be yielded by reference"); '
                    . "phpn_mkref(phpn_retref_box($t)); })";
            }
        } else {
            $val = $e->value !== null ? $this->copyExpr($e->value) : 'PHPN_NULL';
        }
        if ($e->key !== null) {
            $k = $this->tmp();
            return "({ Value $k = " . $this->expr($e->key) . "; phpn_gen_yield(g_, $k, $val); })";
        }
        return "phpn_gen_yield_auto(g_, $val)";
    }
}
