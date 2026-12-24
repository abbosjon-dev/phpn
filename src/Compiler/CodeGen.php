<?php

declare(strict_types=1);

namespace Phpn\Compiler;

use Phpn\Ast as A;
use Phpn\CompileError;

/** Variable scope: PHP name => C expressions */
final class Scope
{
    /** @var array<string, array{lv: string, ptr: string, local: bool}> */
    public array $vars = [];
    /** current class (a method or a closure inside a class) */
    public ?ClassInfo $cls = null;
    /** C expression for $this (null = no object context) */
    public ?string $thisC = null;
    /** $this is always an instance of $cls (a method, or a method's generator; not a closure, which can be rebound) */
    public bool $thisFixed = false;
    /** C expression for static:: (PClass*) */
    public ?string $calledC = null;
    /** C expression for the class scope of member access when it is not fixed (a closure, rebound by Closure::bind) */
    public ?string $scopeExprC = null;
    /** name for __FUNCTION__ */
    public string $display;
    /** return type (PType C expression) and other info */
    public ?string $retType = null;
    public string $retDisplay = '';
    public bool $retStrict = false;
    public bool $retVoid = false;
    public bool $retNullable = false;
    public bool $retNever = false;
    public bool $isGenerator = false;
    /** owning variables (OwnVars): name => C flag */
    public array $owned = [];
    /** the owning variables that are arrays of owned objects: name => true */
    public array $ownedArr = [];
    /** function &gen(): its yields give references */
    public bool $genByRef = false;
    /** type inference: typed locals (name => 'i'|'f'|'n') and the analyzer */
    public array $kinds = [];
    public ?TypeInfer $ti = null;
    public string $typeKey = '';
    /** parameters with a class type that are never rebound in the body: name => class (receiver type for named args) */
    public array $paramClasses = [];
    /** in a closure: the C condition that its class scope is still the one it was compiled in (Closure::bind() can
     * change it), under which paramClasses may be used for slots and direct calls */
    public ?string $paramGuard = null;
    /** func_get_args() & co.: the parameters of a function compiled with argc/argv (methods, closures, argv-style functions) */
    public ?array $argvParams = null;
    /** a closure created outside a class: the class scope for visibility is self_->scope (set by Closure::bind) */
    public bool $dynScope = false;
    /** variables the scope reads but never assigns in any way (reading one warns "Undefined variable") */
    public array $undef = [];
    /** goto: label => try depth; label => forward gotos waiting for it ([out index, tryStack, node]) */
    public array $labels = [];
    /** label => the number of loops around it */
    public array $labelLoops = [];
    public array $pendingGotos = [];

    /** what a closure created here is named after (PHP 8.4: {closure:<where>:<line>}): "f()", "C::m()"; null: the file */
    public ?string $where = null;
    /** a closure's own name, {closure:<where>:<line>} (closures inside it are named after it) */
    public ?string $closureName = null;

    public function __construct(public readonly string $kind, public readonly string $fnName)
    {
        $this->display = $fnName;
    }
}

/**
 * Translates the AST to C code. Every PHP value is a `Value` in C (runtime/phpn.h).
 * Uses the GCC/Clang "statement expression" ({ ... }) extension.
 */
final class CodeGen
{
    use ClassGen;
    use TypeGen;
    use NumGen;
    use PropCheck;
    use OwnVars;

    private const ARITH = ['+' => 'phpn_add', '-' => 'phpn_sub', '*' => 'phpn_mul', '/' => 'phpn_div', '%' => 'phpn_mod',
        '**' => 'phpn_pow', '&' => 'phpn_band', '|' => 'phpn_bor', '^' => 'phpn_bxor', '<<' => 'phpn_shl', '>>' => 'phpn_shr'];
    private const COND_OPS = ['==', '!=', '<>', '===', '!==', '<', '<=', '>', '>=', '&&', '||', 'and', 'or', 'xor'];
    private const CAST_TYPES = ['int' => 'T_INT', 'float' => 'T_FLOAT', 'string' => 'T_STRING', 'bool' => 'T_BOOL', 'array' => 'T_ARRAY', 'object' => 'T_OBJECT'];

    /** @var array<string, A\FunctionDecl> lowercase name => declaration */
    private array $functions = [];
    /** @var array<string, string> constant name => C global */
    private array $userConsts = [];
    /** @var array<string, string> constant name => #[\Deprecated] message */
    private array $deprecatedConsts = [];
    /** the program looks constants up by a name computed at run time (define()/defined()/constant() with an expression) */
    private bool $dynConsts = false;
    /** @var array<string, int> */
    private array $strConsts = [];
    /** @var array<int, true> indexes of K[] used as constant array keys: their hash is kept in KH[] */
    private array $keyHashes = [];
    /** @var array<string, true> */
    private array $globals = [];
    /** @var string[] */
    private array $staticDecls = [];
    /** @var string[] */
    private array $protos = [];
    /** @var string[] */
    private array $defs = [];
    /** @var string[] lines of the current function body */
    private array $out = [];
    private int $indent = 1;
    private int $tmpN = 0;
    private int $labelN = 0;
    private int $closureN = 0;
    private Scope $scope;
    /** @var array<array{brk: string, cont: string}> */
    private array $loops = [];
    private int $curLine = 0;

    /** phpn debug: `#line` directives before statements so gdb/lldb map the C code back to PHP lines (off: no change) */
    public bool $lineDirectives = false;

    /** whether the UI module (Phpn\Ui) is used — links against X11/cairo */
    /** @var string[] enabled modules (ui, net, curl, pdo ...) */
    public array $modules = [];

    /**
     * Builtins that may be called by name at run time ('strlen' passed as a callable, call_user_func(), $f(),
     * function_exists() ...): lowercase name => true, from namesUsedByName() over every compiled source. Only these
     * go into phpn_func_table, so the linker (--gc-sections) drops every builtin the program cannot reach. null: all
     * of them (the eval() interpreter, phpn.json "functions": "all").
     * @var array<string, true>|null
     */
    public ?array $calledByName = null;

    /**
     * The identifiers in PHP source text that are not plain direct calls: every word not followed by "(", and every
     * word right after a quote ('strlen', "array_map"). A builtin a program can call through a string has its name
     * somewhere in the source in one of these forms; comments and unrelated words only keep a few extra entries.
     * @return array<string, true>
     */
    public static function namesUsedByName(string $text): array
    {
        $out = [];
        if (preg_match_all('/(?<![\w$])[A-Za-z_]\w*+(?!\s*\()/', $text, $m)) {
            foreach ($m[0] as $w) {
                $out[strtolower($w)] = true;
            }
        }
        if (preg_match_all('/[\'"]([A-Za-z_]\w*+)/', $text, $m)) {
            foreach ($m[1] as $w) {
                $out[strtolower($w)] = true;
            }
        }
        return $out;
    }

    private function builtinMeta(string $name): ?array
    {
        if (isset(Builtins::FUNCS[$name])) {
            return Builtins::FUNCS[$name];
        }
        foreach ($this->modules as $m) {
            if (isset(Builtins::MODULE_FUNCS[$m][$name])) {
                return Builtins::MODULE_FUNCS[$m][$name];
            }
        }
        return null;
    }

    private function allBuiltins(): array
    {
        $all = Builtins::FUNCS;
        foreach ($this->modules as $m) {
            $all += Builtins::MODULE_FUNCS[$m] ?? [];
        }
        return $all;
    }

    /** @var string[] GC roots: global Value variables */
    private array $gcRoots = [];

    /** @var string[] file index => path (for file/line in exceptions) */
    public array $files = [];

    /**
     * @var array<int, true> file indexes of package code (autoloaded from vendor/ or a dependency): a call to an
     * undefined function there throws Error at run time, as in PHP, instead of failing the build — libraries often
     * keep code paths for extensions phpn does not have behind extension_loaded()/function_exists() checks
     */
    public array $lenientFiles = [];
    /**
     * PHPN_LATE_ERRORS=1: an expression that names something missing (an undefined constant, class or function, too
     * few arguments, ...) throws Error when it runs, as in PHP, instead of failing the build (see LATE_ERRORS)
     */
    public bool $lateErrors = false;
    /** starting values of ini settings (Driver::$ini) */
    public array $ini = [];
    /**
     * the frames record their arguments, for the "args" of stack traces: zend.exception_ignore_args is off at the start
     * (Driver::$ini), or the program may turn it off or reads debug_backtrace(). Functions then all take argc/argv
     * (isArgvFunction()), as PHP shows the arguments that were passed rather than the parameters with their defaults.
     */
    private bool $traceArgs = false;
    private static bool $argvAll = false;
    /** @var string[] package methods compiled as stubs that throw Error ("Class::method(): reason") */
    public array $stubbed = [];

    public function __construct(private readonly string $file)
    {
    }

    /** @param A\Stmt[] $program */
    /**
     * @param A\Stmt[] $program
     * @param A\Stmt[] $prelude standard classes (Exception etc.)
     */
    public function generate(array $program, array $prelude = []): string
    {
        // files a dynamic include may load / code eval() may run: separate functions (their declarations are hoisted
        // like conditional ones; they never belong to the main scope)
        $this->units = array_values(array_filter($program, fn ($s) => $s instanceof A\IncludeUnit));
        $program = array_values(array_filter($program, fn ($s) => !$s instanceof A\IncludeUnit));
        $this->classAliases(array_merge($prelude, $program), $program);
        $this->ownGlobalNames = $this->programGlobalNames($program);
        $this->hoist($prelude);
        $this->hoist($program);
        foreach ($this->units as $u) {
            $this->hoist([new A\If_(new A\BoolLit(true), $u->stmts, [], null)]);
        }
        $this->traceArgs = !self::iniOn($this->ini['zend.exception_ignore_args'] ?? '1') || self::mentionsTraceArgs($program);
        self::$argvAll = $this->traceArgs;
        $this->lazyObjects = self::mentionsLazyObjects($program);
        $diags = $this->compileDiagnostics($program); // before buildAllClasses() copies trait methods into classes
        $this->scanFinally(array_merge($program, $this->units));
        $this->buildAllClasses();

        $this->prepassRefs($program);
        foreach ($this->classes as $ci) {
            $this->prepassRefs($ci->decl->methods);
        }
        // by-reference builtins the program may call by name ($f = 'sort'; $f($a)): their by-reference positions
        foreach (Builtins::REF_FUNCS as $name => $meta) {
            if ($this->calledByName === null || isset($this->calledByName[$name])) {
                $rp = $meta[2] ?? 0;
                // (not the variadic ones, sscanf() and array_multisort(): every later argument of every call through
                // a value would be passed by reference)
                if ($rp !== -1) {
                    $this->closureRefPos[$rp] = true;
                }
            }
        }
        // main (global) scope
        $mainBody = $this->withTypeRetry('main', function () use ($program, $diags): array {
            $this->scope = new Scope('main', 'main');
            $info = $this->collectScope($program);
            foreach ($info['vars'] as $name => $_) {
                $this->bindGlobal($name, true);
            }
            if (!$this->units) { // included files share the global scope
                $this->scope->undef = $this->undefinedReads($program, ['argv', 'argc'], $info, $this->programGlobalNames($program));
            }
            foreach ($info['statics'] as $name => $_) {
                $this->bindStatic($name, 'main');
            }
            $this->out = [];
            $this->indent = 1;
            foreach ($diags as $d) {
                $this->emit($d);
            }
            foreach ($this->boxedGlobals as $n => $_) {
                $this->globals[$n] = true;
                $this->emit('gh_' . self::mangle((string)$n) . ' = g_' . self::mangle((string)$n) . ' = phpn_box();');
            }
            if (isset($info['vars']['argv'])) {
                $this->emit('g_' . self::mangle('argv') . ' = phpn_argv_value();');
            }
            if (isset($info['vars']['argc'])) {
                $this->emit('g_' . self::mangle('argc') . ' = phpn_int(phpn_argv_value().a->count);');
            }
            $this->inferMain($program);
            $this->ownBegin([], $program, true);
            $this->stmts($program);
            if ($this->programHasDestructor()) {
                // what the script's last statements dropped is destructed before it ends (before the shutdown functions)
                $this->emit('phpn_dtor_end_of_script(); ' . $this->dtorPoint());
            }
            return $this->out;
        });

        foreach ($this->functions as $lc => $fn) {
            if (!isset($this->lenientFiles[$fn->fileIdx])) {
                $this->withTypeRetry("fn:$lc", fn () => $this->genFunction($lc, $fn));
                continue;
            }
            // package code: a function phpn cannot compile throws Error when called (see ClassGen::genMethod)
            $np = count($this->protos);
            $nd = count($this->defs);
            try {
                $this->withTypeRetry("fn:$lc", fn () => $this->genFunction($lc, $fn));
            } catch (CompileError $e) {
                $this->genFunctionStub($lc, $fn, $e->getMessage(), $np, $nd);
            }
        }
        foreach ($this->units as $i => $u) {
            $this->genIncludeUnit($i, $u);
        }
        $this->genAllClasses();

        return $this->assemble($mainBody);
    }

    /* ======================= preparation ======================= */

    /**
     * The deprecations PHP reports while it compiles a file (before any of it runs): C statements for the start of
     * main, in source order. Package code (lenient files) reports none.
     * - "Returning from a finally block is deprecated" (PHP 8.6): a return lexically inside a finally block of the
     *   same function
     * @param A\Stmt[] $program
     * @return string[]
     */
    /** static $a; static $a; in one function: PHP's compile error */
    /** an ini value that turns a setting on ("1", "On", "yes", "true") */
    private static function iniOn(string $v): bool
    {
        return !in_array(strtolower(trim($v)), ['', '0', 'off', 'false', 'no', 'none'], true);
    }

    /**
     * class_alias(): a call with constant names (`class_alias('A', 'B')`, `class_alias(A::class, B::class)`) of a class
     * the program declares makes B a compile-time name of A: `new B`, `B::m()`, `instanceof B`, type declarations,
     * `extends B` and `catch (B)` name A itself (B::class stays "B", as in PHP). The call still runs, so that names made
     * at run time (`new $name`, class_exists()) find the alias too. A call with other arguments only works at run time:
     * then, as with spl_autoload_register() in the program's own code, a class name the program does not declare is
     * looked up when the code runs (lateClasses) instead of being a build error.
     * @param A\Stmt[] $all prelude and program
     * @param A\Stmt[] $program
     */
    private function classAliases(array $all, array $program): void
    {
        $declared = [];
        $calls = [];
        $walk = function (mixed $node) use (&$walk, &$declared, &$calls): void {
            if (is_array($node)) {
                foreach ($node as $n) {
                    $walk($n);
                }
                return;
            }
            if (!$node instanceof A\Node) {
                return;
            }
            if ($node instanceof A\ClassDecl) {
                $declared[strtolower($node->name)] = $node->name;
            } elseif ($node instanceof A\Call && in_array(strtolower(ltrim($node->fallback ?? $node->name, '\\')), ['class_alias', 'spl_autoload_register'], true)) {
                $calls[] = $node;
            }
            foreach (get_object_vars($node) as $v) {
                if (is_array($v) || $v instanceof A\Node) {
                    $walk($v);
                }
            }
        };
        $walk($all);
        $own = fn (A\Node $n): bool => !isset($this->lenientFiles[$n->fileIdx])
            && !str_starts_with((string)($this->files[$n->fileIdx] ?? ''), dirname(__DIR__, 2) . '/lib/');
        $constName = function (?A\Arg $a): ?string {
            $v = $a?->value;
            if ($a === null || $a->unpack || $a->name !== null) {
                return null;
            }
            if ($v instanceof A\StrLit) {
                return ltrim($v->value, '\\');
            }
            if ($v instanceof A\ClassConstFetch && is_string($v->class) && strtolower($v->name) === 'class'
                && !in_array(strtolower($v->class), ['self', 'static', 'parent'], true)) {
                return ltrim($v->class, '\\');
            }
            return null;
        };
        $map = [];
        foreach ($calls as $c) {
            if (strtolower(ltrim($c->fallback ?? $c->name, '\\')) === 'spl_autoload_register') {
                $this->lateClasses = $this->lateClasses || $own($c);
                continue;
            }
            $orig = $constName($c->args[0] ?? null);
            $alias = $constName($c->args[1] ?? null);
            if ($orig === null || $alias === null) {
                $this->lateClasses = $this->lateClasses || $own($c);
                continue;
            }
            $reserved = in_array(strtolower(substr(strrchr('\\' . $alias, '\\'), 1)), ['self', 'static', 'parent', 'bool', 'false', 'float', 'int',
                'null', 'string', 'true', 'void', 'never', 'iterable', 'object', 'mixed', 'array', 'callable'], true);
            if (!isset($declared[strtolower($alias)]) && !$reserved) { // a reserved name is an error when the call runs
                $map[strtolower($alias)] = $orig;
            }
        }
        // an alias of an alias names the class itself
        foreach ($map as $lc => $orig) {
            for ($i = 0; $i < 16 && isset($map[strtolower($orig)]); $i++) {
                $orig = $map[strtolower($orig)];
            }
            if (isset($declared[strtolower($orig)])) {
                $map[$lc] = $declared[strtolower($orig)];
            } else {
                unset($map[$lc]);
                $this->lateClasses = true; // aliases a class the program does not declare: at run time
            }
        }
        if ($map) {
            $this->renameClassRefs($all, $map);
        }
    }

    /** @param array<string, string> $map lowercase alias => class name */
    private function renameClassRefs(mixed $node, array $map): void
    {
        if (is_array($node)) {
            foreach ($node as $n) {
                $this->renameClassRefs($n, $map);
            }
            return;
        }
        if (!$node instanceof A\Node) {
            return;
        }
        $name = fn (string $n): string => $map[strtolower(ltrim($n, '\\'))] ?? $n;
        $type = fn (?string $t): ?string => $t === null ? null
            : preg_replace_callback('/[A-Za-z_\x80-\xff\\\\][A-Za-z0-9_\x80-\xff\\\\]*/', fn ($m) => $name($m[0]), $t);
        switch (true) {
            case $node instanceof A\ClassDecl:
                if ($node->parent !== null) {
                    $node->parent = $name($node->parent);
                }
                $node->interfaces = array_map($name, $node->interfaces);
                break;
            case $node instanceof A\FunctionDecl:
            case $node instanceof A\Closure:
            case $node instanceof A\MethodDecl:
                $node->returnType = $type($node->returnType);
                break;
            case $node instanceof A\ClassConstFetch:
                if (is_string($node->class) && strtolower($node->name) !== 'class') {
                    $node->class = $name($node->class);
                }
                break;
            case $node instanceof A\New_:
            case $node instanceof A\StaticCall:
            case $node instanceof A\StaticPropFetch:
            case $node instanceof A\Instanceof_:
                if (is_string($node->class)) {
                    $node->class = $name($node->class);
                }
                break;
            case $node instanceof A\CatchClause:
                $node->types = array_map($name, $node->types);
                break;
            case $node instanceof A\Param:
            case $node instanceof A\PropDecl:
                $node->type = $type($node->type);
                break;
        }
        foreach (get_object_vars($node) as $k => $v) {
            if ($k !== 'line' && $k !== 'fileIdx' && (is_array($v) || $v instanceof A\Node)) {
                $this->renameClassRefs($v, $map);
            }
        }
    }

    /** the program makes lazy objects (ReflectionClass::newLazyGhost() ...): see ClassGen::$lazyObjects */
    private static function mentionsLazyObjects(mixed $node): bool
    {
        if (is_array($node)) {
            foreach ($node as $n) {
                if (self::mentionsLazyObjects($n)) {
                    return true;
                }
            }
            return false;
        }
        if (!$node instanceof A\Node) {
            return false;
        }
        if ($node instanceof A\MethodCall && is_string($node->name)
            && in_array(strtolower($node->name), ['newlazyghost', 'newlazyproxy', 'resetaslazyghost', 'resetaslazyproxy'], true)) {
            return true;
        }
        foreach (get_object_vars($node) as $v) {
            if ((is_array($v) || $v instanceof A\Node) && self::mentionsLazyObjects($v)) {
                return true;
            }
        }
        return false;
    }

    /** the program names zend.exception_ignore_args or calls debug_backtrace() / debug_print_backtrace() */
    private static function mentionsTraceArgs(mixed $node): bool
    {
        if (is_array($node)) {
            foreach ($node as $n) {
                if (self::mentionsTraceArgs($n)) {
                    return true;
                }
            }
            return false;
        }
        if (!$node instanceof A\Node) {
            return false;
        }
        if ($node instanceof A\StrLit && $node->value === 'zend.exception_ignore_args') {
            return true;
        }
        if ($node instanceof A\Call && in_array(strtolower(ltrim($node->fallback ?? $node->name, '\\')), ['debug_backtrace', 'debug_print_backtrace'], true)) {
            return true;
        }
        foreach (get_object_vars($node) as $v) {
            if ((is_array($v) || $v instanceof A\Node) && self::mentionsTraceArgs($v)) {
                return true;
            }
        }
        return false;
    }

    private function checkStaticDups(mixed $body): void
    {
        $seen = [];
        $walk = function (mixed $node) use (&$walk, &$seen): void {
            if (is_array($node)) {
                foreach ($node as $n) {
                    $walk($n);
                }
                return;
            }
            if (!$node instanceof A\Node || $node instanceof A\FunctionDecl || $node instanceof A\ClassDecl || $node instanceof A\Closure) {
                return;
            }
            if ($node instanceof A\StaticVar) {
                foreach ($node->vars as [$name]) {
                    if (isset($seen[$name])) {
                        $this->error("Duplicate declaration of static variable \$$name", $node);
                    }
                    $seen[$name] = true;
                }
            }
            foreach (get_object_vars($node) as $k => $v) {
                if ($k !== 'line' && (is_array($v) || $v instanceof A\Node)) {
                    $walk($v);
                }
            }
        };
        $walk($body);
    }

    /** a literal default value the parameter type does not accept: PHP's compile error */
    private function checkDefaultType(A\Param $p): void
    {
        $d = $p->default;
        if ($d instanceof A\NullLit && $p->promote && !str_starts_with($p->type, '?') && strtolower($p->type) !== 'mixed'
            && !in_array('null', array_map('strtolower', explode('|', $p->type)), true)) {
            // a promoted property is not made nullable implicitly
            $this->error("Cannot use null as default value for parameter \${$p->name} of type {$p->type}", $p);
        }
        $lit = match (true) {
            $d instanceof A\IntLit => 'int', $d instanceof A\FloatLit => 'float', $d instanceof A\StrLit => 'string',
            $d instanceof A\BoolLit => 'bool', $d instanceof A\ArrayLit => 'array', default => null,
        };
        if ($lit === null || str_contains($p->type, '&') || str_contains($p->type, '(')) {
            return;
        }
        $parts = array_map(fn ($x) => strtolower(ltrim($x, '\\')), explode('|', ltrim($p->type, '?')));
        $ok = in_array('mixed', $parts, true) || match ($lit) {
            'int' => in_array('int', $parts, true) || in_array('float', $parts, true),
            'float' => in_array('float', $parts, true),
            'string' => in_array('string', $parts, true),
            'bool' => in_array('bool', $parts, true) || in_array($d->value ? 'true' : 'false', $parts, true),
            'array' => in_array('array', $parts, true) || in_array('iterable', $parts, true),
        };
        if (!$ok) {
            $shown = preg_replace_callback('/[\w\\\\]+/', fn ($m) => match (strtolower($m[0])) {
                'iterable' => 'Traversable|array',
                'int', 'float', 'string', 'bool', 'array', 'object', 'callable', 'null', 'false', 'true', 'mixed' => strtolower($m[0]),
                default => ltrim($m[0], '\\'),
            }, $p->type);
            $this->error("Cannot use $lit as default value for parameter \${$p->name} of type $shown", $p);
        }
    }

    private function compileDiagnostics(array $program): array
    {
        $found = [];
        $cls = [];
        $walk = function (mixed $node, bool $inFinally) use (&$walk, &$found, &$cls): void {
            if (is_array($node)) {
                foreach ($node as $n) {
                    $walk($n, $inFinally);
                }
                return;
            }
            if (!$node instanceof A\Node || isset($this->lenientFiles[$node->fileIdx])) {
                return;
            }
            if ($node instanceof A\ClassDecl) {
                if (!str_contains($node->name, '@') && ($m = self::reservedNameDeprecation(substr(strrchr('\\' . $node->name, '\\'), 1), match (true) {
                    ($node->flags & A\ClassDecl::ENUM) !== 0 => 'an enum name',
                    ($node->flags & A\ClassDecl::INTERFACE) !== 0 => 'an interface name',
                    ($node->flags & A\ClassDecl::TRAIT) !== 0 => 'a trait name',
                    default => 'a class name',
                })) !== null) {
                    $found[] = [$node->fileIdx, $node->line, 8192, $m];
                }
                $this->checkMagicMethods($node, $found);
                if (!($node->flags & (A\ClassDecl::INTERFACE | A\ClassDecl::TRAIT)) && !str_contains($node->name, '@')
                    && !$this->isInternalFile($node->fileIdx)
                    && $this->declImplements($node, 'serializable')
                    && (!$this->declHasMethod($node, '__serialize') || !$this->declHasMethod($node, '__unserialize'))) {
                    $found[] = [$node->fileIdx, $node->line, 8192, ltrim($node->name, '\\') . ' implements the Serializable interface, which is'
                        . ' deprecated. Implement __serialize() and __unserialize() instead (or in addition, if support for old PHP'
                        . ' versions is necessary)'];
                }
                $cls[] = $node->name;
                foreach (get_object_vars($node) as $k => $v) {
                    if ($k !== 'line' && (is_array($v) || $v instanceof A\Node)) {
                        $walk($v, false);
                    }
                }
                array_pop($cls);
                return;
            }
            if ($node instanceof A\FunctionDecl
                && in_array(strtolower($short = substr(strrchr('\\' . $node->name, '\\'), 1)), ['readonly', 'let', 'is'], true)) {
                $found[] = [$node->fileIdx, $node->line, 8192, "Calling a function \"$short\" is deprecated since 8.6"];
            }
            if ($node instanceof A\FunctionDecl || $node instanceof A\MethodDecl || $node instanceof A\Closure) {
                $inFinally = false; // a function of its own
                // T $p = null: PHP 8.4 deprecates the implicit nullable type
                $fname = match (true) {
                    $node instanceof A\FunctionDecl => $node->name,
                    $node instanceof A\MethodDecl => ($cls ? end($cls) . '::' : '') . $node->name,
                    default => '{closure:' . ($this->files[$node->fileIdx] ?? '') . ':' . $node->line . '}',
                };
                if (!$node instanceof A\Closure || !$node->isArrow) {
                    $this->checkStaticDups($node->body ?? []);
                }
                foreach ($node->params as $p) {
                    $t = $p->type;
                    if ($t !== null && $p->default !== null) {
                        $this->checkDefaultType($p);
                    }
                    if ($t !== null && $p->default instanceof A\NullLit && !str_starts_with($t, '?') && !$p->promote
                        && !in_array('null', array_map('strtolower', preg_split('/[|&()]/', $t)), true) && strtolower($t) !== 'mixed') {
                        $found[] = [$p->fileIdx, $p->line ?: $node->line, 8192, "$fname(): Implicitly marking parameter \${$p->name}"
                            . ' as nullable is deprecated, the explicit nullable type must be used instead'];
                    }
                }
            }
            if ($node instanceof A\Foreach_) {
                // foreach ($a as $this), as $this => ..., as [$this]: zend_compile_foreach()
                $targets = [$node->keyVar, $node->valueVar];
                while ($targets) {
                    $t = array_pop($targets);
                    if ($t instanceof A\Variable && $t->name === 'this') {
                        $this->error('Cannot re-assign $this', $node);
                    }
                    if ($t instanceof A\ArrayLit) {
                        foreach ($t->items as $it) {
                            $targets[] = $it?->value;
                        }
                    }
                }
            }
            if ($node instanceof A\Return_ && $inFinally) {
                $found[] = [$node->fileIdx, $node->line, 8192, 'Returning from a finally block is deprecated'];
            }
            if ($node instanceof A\Try_) {
                $walk($node->body, $inFinally);
                $walk($node->catches, $inFinally);
                $walk($node->finally ?? [], true);
                return;
            }
            foreach (get_object_vars($node) as $k => $v) {
                if ($k !== 'line' && (is_array($v) || $v instanceof A\Node)) {
                    $walk($v, $inFinally);
                }
            }
        };
        $walk($program, false);
        $idx = array_flip(array_map('strval', $this->files));
        foreach (\Phpn\Lexer::$deprecations as [$file, $line, $msg]) {
            $fi = $idx[$file] ?? null;
            if ($fi !== null && !isset($this->lenientFiles[$fi])) {
                $found[] = [$fi, $line, 8192, $msg];
            }
        }
        \Phpn\Lexer::$deprecations = [];
        usort($found, fn ($a, $b) => [$a[0], $a[1]] <=> [$b[0], $b[1]]);
        return array_map(fn ($d) => 'phpn_line = ' . self::loc($d[0], $d[1]) . "; phpn_error({$d[2]}, " . $this->cStr($d[3]) . ');', $found);
    }

    /** whether a class declaration implements an interface (through its parents and interfaces), before classes are built */
    private function declImplements(A\ClassDecl $d, string $iface, int $depth = 0): bool
    {
        if ($depth > 64) {
            return false;
        }
        foreach (array_merge($d->interfaces, $d->parent !== null ? [$d->parent] : []) as $n) {
            $lc = strtolower(ltrim($n, '\\'));
            if ($lc === $iface) {
                return true;
            }
            $ci = $this->classes[$lc] ?? null;
            if ($ci !== null && $this->declImplements($ci->decl, $iface, $depth + 1)) {
                return true;
            }
        }
        return false;
    }

    /** whether a class declaration has a method (its own, its traits' or its parents'), before classes are built */
    private function declHasMethod(A\ClassDecl $d, string $lc, int $depth = 0): bool
    {
        if ($depth > 64) {
            return false;
        }
        foreach ($d->methods as $m) {
            if (strtolower($m->name) === $lc) {
                return true;
            }
        }
        foreach (array_merge($d->traits, $d->parent !== null ? [$d->parent] : []) as $n) {
            $ci = $this->classes[strtolower(ltrim($n, '\\'))] ?? null;
            if ($ci !== null && $this->declHasMethod($ci->decl, $lc, $depth + 1)) {
                return true;
            }
        }
        return false;
    }

    /** zend_register_constant(): a constant named "_", "let" or "is" (also in a namespace) is deprecated (8.6) */
    public static function constNameDeprecation(string $name): ?string
    {
        foreach (['_', 'let', 'is'] as $w) {
            if (($w === '_' ? $name === $w : strcasecmp($name, $w) === 0) || str_ends_with($name, '\\' . $w)) {
                return "Calling a constant \"$w\" is deprecated since 8.6";
            }
        }
        return null;
    }

    /** zend_assert_valid_class_name(): "_" (8.4), "let" and "is" (8.6) as the unqualified name of a class */
    public static function reservedNameDeprecation(string $short, string $type): ?string
    {
        return match (true) {
            $short === '_' => "Using \"_\" as $type is deprecated since 8.4",
            strcasecmp($short, 'let') === 0 => "Using \"let\" as $type is deprecated since 8.6",
            strcasecmp($short, 'is') === 0 => "Using \"is\" as $type is deprecated since 8.6",
            default => null,
        };
    }

    /** the functions' file and line are kept (ReflectionFunction finds the attributes of a closure by them) */
    public bool $closureWhere = false;

    private function error(string $msg, ?A\Node $node = null, string $hint = ''): never
    {
        $file = $node !== null && isset($this->files[$node->fileIdx]) ? $this->files[$node->fileIdx] : $this->file;
        throw new CompileError($msg, $file, $node?->line ?: $this->curLine, 0, $hint);
    }

    /** "Did you mean ...?" — the closest name (levenshtein) */
    private function suggest(string $name, array $candidates, string $suffix = '()'): string
    {
        $best = null;
        $bestD = PHP_INT_MAX;
        $lc = strtolower($name);
        foreach ($candidates as $c) {
            if (str_starts_with((string)$c, '__phpn')) {
                continue;
            }
            $d = levenshtein($lc, strtolower((string)$c));
            if ($d < $bestD) {
                [$best, $bestD] = [$c, $d];
            }
        }
        return $best !== null && $bestD <= max(2, intdiv(strlen($name), 3)) ? "did you mean `$best$suffix`?" : '';
    }

    /**
     * "eval": "interpreter" in phpn.json: functions and classes the program does not declare may be declared by
     * eval()'d code, so they are looked up when the code runs instead of being build errors. (When the interpreter is
     * linked in only because the program needs it, an unknown name stays a build error: it is most likely a typo.)
     */
    public bool $lateNames = false;
    /**
     * class names the program does not declare are looked up when the code runs: the program registers an autoloader
     * (spl_autoload_register()) or makes class aliases at run time (class_alias() with names not known at build time)
     */
    private bool $lateClasses = false;

    /**
     * With late names, a class the program does not declare may be declared by eval()'d code: `new X`, `X::m()`,
     * `X::C`, `X::$p` and `instanceof X` name it with a string looked up when the code runs.
     */
    private function interpClassRef(A\Expr $e): A\Expr
    {
        $lc = strtolower(ltrim($e->class, '\\'));
        if (isset($this->classes[$lc]) || in_array($lc, ['self', 'static', 'parent', 'closure', 'generator'], true)
            || ($e instanceof A\ClassConstFetch && strtolower($e->name) === 'class') || ($e instanceof A\New_ && $e->anonClass !== null)) {
            return $e;
        }
        $e = clone $e;
        $name = new A\StrLit(ltrim($e->class, '\\'));
        $name->line = $e->line;
        $name->fileIdx = $e->fileIdx;
        $e->class = $name;
        return $e;
    }

    private function undefinedFunction(string $name, A\Node $n): string
    {
        if ($this->lateNames) {
            // the function may be declared by eval()'d code: looked up when called
            $fname = $n instanceof A\Call && $n->fallback !== null ? $n->fallback : $name;
            $nameC = 'phpn_str_cstr(' . $this->cStr(ltrim($fname, '\\')) . ')';
            if ($n instanceof A\Call) {
                $a = $this->callArgs($n->args);
                return self::wrap($a['pre'], "phpn_call_value($nameC, {$a['argc']}, {$a['argv']})");
            }
            return "phpn_closure_from_callable($nameC)";
        }
        if (isset($this->lenientFiles[$n->fileIdx])) {
            return '(phpn_throwf(&cls_Error, "Call to undefined function %s()", ' . $this->cStr($name) . '), phpn_null())';
        }
        $names = array_merge(array_map(fn ($f) => $f->name, array_values($this->functions)), array_keys($this->allBuiltins()));
        $short = ltrim(strrchr('\\' . $name, '\\'), '\\');
        $this->error("Call to undefined function $name()", $n, $this->suggest($short, $names));
    }

    /** Collect function and constant declarations up front (hoisting, as in PHP) */
    /** @var array<int, true> declarations seen multiple times via include */
    private array $hoisted = [];

    /** @var array<string, true> functions declared inside a condition or another function (lowercase) */
    private array $condFunctions = [];

    private function hoist(array $program): void
    {
        // $cond: inside an if/loop/try/function body — a declaration PHP only makes when that code runs
        $walk = function (mixed $node, bool $cond = false) use (&$walk): void {
            if (is_array($node)) {
                foreach ($node as $n) {
                    $walk($n, $cond);
                }
                return;
            }
            if (!$node instanceof A\Node) {
                return;
            }
            $isDecl = $node instanceof A\FunctionDecl || $node instanceof A\ClassDecl || $node instanceof A\ConstDecl
                || $node instanceof A\IncludeBlock;
            if ($isDecl) {
                $id = spl_object_id($node);
                if (isset($this->hoisted[$id])) {
                    return;
                }
                $this->hoisted[$id] = true;
            }
            if ($node instanceof A\FunctionDecl) {
                $lc = strtolower($node->name);
                $builtin = isset(Builtins::FUNCS[$lc]) || isset(Builtins::REF_FUNCS[$lc]) || isset(Builtins::ALIASES[$lc])
                    || in_array($lc, ['define', 'isset', 'empty', 'exit', 'die', 'print', 'echo'], true);
                // polyfills: `if (!function_exists('f')) { function f() {...} }` where f exists elsewhere — the
                // unconditional declaration (or the built-in, or the first conditional one) is the one that runs
                if ($cond && ($builtin || isset($this->functions[$lc]))) {
                    return;
                }
                if (isset($this->functions[$lc]) && isset($this->condFunctions[$lc]) && !$cond) {
                    unset($this->functions[$lc], $this->condFunctions[$lc]);
                }
                if (isset($this->functions[$lc])) {
                    $prev = $this->functions[$lc];
                    $this->error("Cannot redeclare function {$node->name}()" . (isset($this->files[$prev->fileIdx]) && $prev->line
                        ? ' (previously declared in ' . $this->files[$prev->fileIdx] . ':' . $prev->line . ')' : ''), $node);
                }
                if ($builtin) {
                    $this->error("Cannot redeclare function {$node->name}() (built-in)", $node);
                }
                if ($cond) {
                    $this->condFunctions[$lc] = true;
                }
                if ($node->byRefReturn) {
                    self::markRefReturns($node->body);
                }
                $this->functions[$lc] = $node;
                $walk($node->body, true);
                return;
            }
            if ($node instanceof A\ClassDecl) {
                if ($cond && isset($this->classes[strtolower($node->name)]) && isset($this->lenientFiles[$node->fileIdx])) {
                    // package code: if (!class_exists(X::class)) { class X ... } in a second file (one of two
                    // variants chosen at run time): the first declaration is used
                    return;
                }
                $prev = $this->classes[strtolower($node->name)] ?? null;
                $libDir = dirname(__DIR__, 2) . '/lib/';
                if ($prev && (!str_contains($node->name, '\\') || str_starts_with($this->files[$prev->decl->fileIdx] ?? '', $libDir)
                        || str_starts_with($this->files[$node->fileIdx] ?? '', $libDir))
                    && isset($this->lenientFiles[$node->fileIdx]) !== isset($this->lenientFiles[$prev->decl->fileIdx])) {
                    // a package polyfill of a class phpn provides itself (symfony/polyfill-intl-normalizer's Normalizer,
                    // symfony/polyfill-time's Time\Duration stub): phpn's class is kept, as PHP that has it never loads
                    // the stub
                    if (isset($this->lenientFiles[$node->fileIdx])) {
                        return;
                    }
                    unset($this->classes[strtolower($node->name)]);
                }
                $this->registerClass($node);
                // anonymous classes (and conditional declarations) inside its methods
                foreach ($node->methods as $m) {
                    $walk($m->body ?? [], true);
                }
                return;
            }
            if ($node instanceof A\ConstDecl) {
                foreach ($node->consts as [$name, $_]) {
                    $this->declareConst($name, $node);
                    if (($msg = $this->deprecatedMsg($node->attrs, "Constant $name")) !== null) {
                        $this->deprecatedConsts[$name] = $msg;
                    }
                }
            }
            if ($node instanceof A\Call && (strtolower(ltrim($node->name, '\\')) === 'define' || $node->fallback === 'define')
                && !isset($this->functions['define'])) {
                if (count($node->args) < 2) {
                    $this->error('define() expects at least 2 arguments, ' . count($node->args) . ' given', $node);
                }
                $node->name = 'define';
                $node->fallback = null;
                if ($node->args[0]->value instanceof A\StrLit) {
                    $this->declareConst(ltrim($node->args[0]->value->value, '\\'), $node, true);
                } else {
                    $this->dynConsts = true;
                }
            }
            if ($node instanceof A\Call && in_array(strtolower(ltrim($node->fallback ?? $node->name, '\\')), ['defined', 'constant'], true)
                && (!isset($node->args[0]) || !$node->args[0]->value instanceof A\StrLit)) {
                $this->dynConsts = true;
            }
            $inner = $cond || !($node instanceof A\IncludeBlock || $node instanceof A\ExprStmt || $node instanceof A\Block
                || $node instanceof A\Namespace_);
            foreach (get_object_vars($node) as $k => $v) {
                if (is_array($v) || $v instanceof A\Node) {
                    $walk($v, $inner);
                }
            }
        };
        $walk($program);
    }

    /** a partial application (PHP 8.6) whose argument count cannot fit the function: PHP's ArgumentCountError message */
    private function pfaArgError(A\Expr $call): ?string
    {
        if (!$call instanceof A\Call || !is_string($call->name)) {
            return null;
        }
        $given = 0;
        $rest = false;
        foreach ($call->args as $a) {
            if ($a->value instanceof A\Placeholder && $a->value->variadic) {
                $rest = true;
            } elseif ($a->name === null && !$a->unpack) {
                $given++;
            } else {
                return null; // named arguments: checked when called
            }
        }
        $lc = strtolower(ltrim($call->name, '\\'));
        $fn = $this->functions[$lc] ?? ($call->fallback !== null ? $this->functions[strtolower($call->fallback)] ?? null : null);
        if ($fn !== null) {
            $name = ltrim($fn->name, '\\');
            $min = 0;
            $max = 0;
            foreach ($fn->params as $p) {
                if ($p->variadic) {
                    $max = -1;
                    break;
                }
                $max++;
                if ($p->default === null) {
                    $min = $max;
                }
            }
        } else {
            $b = Builtins::FUNCS[$lc] ?? (($call->fallback !== null) ? Builtins::FUNCS[strtolower($call->fallback)] ?? null : null);
            if ($b === null) {
                return null;
            }
            $name = $call->fallback !== null && !isset(Builtins::FUNCS[$lc]) ? $call->fallback : ltrim($call->name, '\\');
            [$min, $max] = $b;
        }
        $what = null;
        if ($max >= 0 && $given > $max) {
            $what = ($min === $max ? 'exactly' : 'at most') . " $max";
        } elseif (!$rest && $given < $min) {
            $what = ($min === $max ? 'exactly' : 'at least') . " $min";
        }
        return $what === null ? null
            : "Partial application of $name() expects $what argument" . (str_ends_with($what, ' 1') ? '' : 's') . ", $given given";
    }

    /** literal string argument of an attribute: by name, or at a position */
    private static function attrArg(array $args, string $name, int $pos): ?string
    {
        foreach ($args as $i => $a) {
            if ($a->name === $name || ($a->name === null && $i === $pos)) {
                return $a->value instanceof A\StrLit ? $a->value->value : null;
            }
        }
        return null;
    }

    /** E_USER_DEPRECATED message of a #[\Deprecated] declaration ($what: "Function foo()", "Constant X", ...) */
    private function deprecatedMsg(array $attrs, string $what): ?string
    {
        if (!isset($attrs['deprecated'])) {
            return null;
        }
        $args = $attrs['deprecated'];
        foreach ($args as $a) {
            if (!$a->value instanceof A\StrLit && !$a->value instanceof A\NullLit) {
                return null; // not a literal: built when it is raised (phpn_attr_message())
            }
        }
        $since = self::attrArg($args, 'since', 1);
        $msg = self::attrArg($args, 'message', 0);
        return "$what is deprecated" . ($since !== null && $since !== '' ? " since $since" : '')
            . ($msg !== null && $msg !== '' ? ", $msg" : '');
    }

    /** the #[\NoDiscard] warning for a call whose result a statement throws away (null: none; [C statement]: built at run time) */
    private function noDiscardMsg(A\Expr $e): string|array|null
    {
        $attrs = null;
        if ($e instanceof A\Call && is_string($e->name)) {
            $fn = $this->functions[strtolower(ltrim($e->name, '\\'))]
                ?? ($e->fallback !== null ? $this->functions[strtolower($e->fallback)] ?? null : null);
            if ($fn !== null) {
                $attrs = $fn->attrs;
                $what = 'function ' . ltrim($fn->name, '\\') . '()';
            }
        } elseif (($e instanceof A\MethodCall || $e instanceof A\StaticCall) && is_string($e->name)) {
            $cls = null;
            if ($e instanceof A\MethodCall) {
                $cls = $this->receiverClass($e->obj);
            } elseif (is_string($e->class) && ($this->scope->cls !== null || !in_array(strtolower($e->class), ['self', 'parent', 'static'], true))) {
                $cls = $this->resolveClassName($e->class, $e);
            }
            $mi = $cls?->methods[strtolower($e->name)] ?? null;
            if ($mi !== null) {
                $attrs = $mi['node']->attrs;
                $what = 'method ' . $mi['decl']->name() . '::' . $mi['node']->name . '()';
            }
        }
        if (!isset($attrs['nodiscard'])) {
            return null;
        }
        $base = "The return value of $what should either be used or intentionally ignored by casting it as (void)";
        foreach ($attrs['nodiscard'] as $i => $a) {
            if (($a->name === 'message' || ($a->name === null && $i === 0)) && !$a->value instanceof A\StrLit && !$a->value instanceof A\NullLit) {
                // not a literal string: checked and converted when the warning is raised
                $strict = isset($this->strictFiles[$a->fileIdx]) ? 'true' : 'false';
                return ['phpn_user_nodiscard_v(' . $this->cStr($base) . ', ' . $this->expr($a->value) . ", $strict);"];
            }
        }
        $msg = self::attrArg($attrs['nodiscard'], 'message', 0);
        return $base . ($msg !== null && $msg !== '' ? ", $msg" : '');
    }

    /** @var array<string, string> "<node id>:<name>" of a const statement that declares a constant again => user|builtin */
    private array $dupConsts = [];

    private function declareConst(string $name, A\Node $node, bool $define = false): void
    {
        if ($define && (isset($this->userConsts[$name]) || isset(Builtins::CONSTANTS[$name]))) {
            return; // define() of a constant that exists: a warning at run time
        }
        if (isset($this->userConsts[$name]) || isset(Builtins::CONSTANTS[$name])) {
            // const X = ...; again: a warning when it runs, the constant keeps its value (PHP 8.6)
            $this->dupConsts[spl_object_id($node) . ':' . $name] = isset($this->userConsts[$name]) ? 'user' : 'builtin';
            return;
        }
        $this->userConsts[$name] = 'c_' . self::mangle($name);
    }

    /**
     * Collects the variables of a scope (does not descend into nested functions).
     * @return array{vars: array<string,true>, globals: array<string,true>, statics: array<string,true>}
     */
    private function collectScope(mixed $root): array
    {
        $vars = $globals = $statics = $refs = [];
        $walk = function (mixed $node) use (&$walk, &$vars, &$globals, &$statics, &$refs): void {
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
                foreach ($this->closureCaptures($node) as $name) {
                    $vars[$name] = true;
                }
                foreach ($node->uses as $u) {
                    if ($u->byRef) {
                        $refs[$u->name] = true;
                    }
                }
                return;
            }
            if ($node instanceof A\AssignRef) {
                foreach ([$node->target, $node->source] as $side) {
                    if ($side instanceof A\Variable) {
                        $refs[$side->name] = true;
                    }
                }
            }
            if ($this->yieldRefs && $node instanceof A\Yield_ && $node->value instanceof A\Variable) {
                $refs[$node->value->name] = true; // function &gen(): yield $x gives a reference to $x
            }
            // a variable passed to a by-reference parameter of a generator method or closure: boxed, so the generator
            // can keep the reference after the call returns
            $gpos = null;
            if (($node instanceof A\MethodCall || $node instanceof A\StaticCall) && is_string($node->name)) {
                $gpos = $this->genMethodRefParams[strtolower($node->name)] ?? null;
            } elseif ($node instanceof A\CallValue && $this->genClosureRefPos) {
                $gpos = $this->genClosureRefPos;
            }
            foreach ($gpos ?? [] as $i => $_) {
                $arg = $node->args[$i] ?? null;
                if ($arg instanceof A\Arg && $arg->name === null && $arg->value instanceof A\Variable) {
                    $refs[$arg->value->name] = true;
                }
            }
            if ($node instanceof A\Call && $this->genRefParams) {
                $pos = $this->genRefParams[strtolower(ltrim($node->name, '\\'))]
                    ?? ($node->fallback !== null ? $this->genRefParams[strtolower(ltrim($node->fallback, '\\'))] ?? null : null);
                foreach ($pos ?? [] as $i => $_) {
                    $arg = $node->args[$i] ?? null;
                    if ($arg instanceof A\Arg && $arg->name === null && $arg->value instanceof A\Variable) {
                        $refs[$arg->value->name] = true;
                    }
                }
            }
            if ($node instanceof A\Foreach_ && $node->byRef && $node->valueVar instanceof A\Variable) {
                $refs[$node->valueVar->name] = true;
            }
            if ($node instanceof A\ArrayItem && $node->byRef && $node->value instanceof A\Variable) {
                $refs[$node->value->name] = true; // [&$x]: the element shares $x's box
            }
            if ($node instanceof A\CatchClause && $node->var !== null) {
                $vars[$node->var] = true;
            }
            if ($node instanceof A\DynInclude || $node instanceof A\DynEval) {
                // the variables the scope does not declare (runtime/stdlib.c phpn_scope_dynvar()): made by extract()
                // for the included file, or by interpreted code
                $vars[''] = true;
            }
            if ($node instanceof A\Variable) {
                $vars[$node->name] = true;
            } elseif ($node instanceof A\Global_) {
                foreach ($node->names as $n) {
                    $globals[$n] = true;
                }
            } elseif ($node instanceof A\StaticVar) {
                foreach ($node->vars as [$n, $_]) {
                    $statics[$n] = true;
                }
            }
            foreach (get_object_vars($node) as $k => $v) {
                if ($k !== 'line') {
                    $walk($v);
                }
            }
        };
        $walk($root);
        unset($vars['this'], $refs['this']); // $this is bound separately (Scope::$thisC)
        return ['vars' => $vars, 'globals' => $globals, 'statics' => $statics, 'refs' => $refs];
    }

    /**
     * The variables a scope reads but never assigns in any way: every read of one gives null with PHP's
     * "Undefined variable" warning. Conservative: a variable that appears in any position that could define it
     * (assignment target, foreach, list(), call argument (by reference), isset/empty/??, unset, global, static,
     * catch, closure use, arrow function) counts as defined, and a scope with $$, include, eval, extract(),
     * compact(), get_defined_vars() or parse_str() gets no warnings at all.
     * @param string[] $exclude parameters and captures
     * @param array<string, true> $globalNames for the global scope: names functions bind with `global`
     *        (['*' => true]: $GLOBALS is used, no warnings)
     * @return array<string, true>
     */
    private function undefinedReads(mixed $body, array $exclude, array $info, array $globalNames = []): array
    {
        if (isset($globalNames['*']) || isset($info['vars'][''])) {
            return [];
        }
        $def = [];
        $off = false;
        $markAll = function (mixed $node) use (&$markAll, &$def): void {
            if (is_array($node)) {
                foreach ($node as $n) {
                    $markAll($n);
                }
                return;
            }
            if (!$node instanceof A\Node || $node instanceof A\FunctionDecl || $node instanceof A\ClassDecl) {
                return;
            }
            if ($node instanceof A\Variable) {
                $def[$node->name] = true;
            } elseif ($node instanceof A\Closure) {
                foreach ($node->uses as $u) {
                    $def[$u->name] = true;
                }
                if (!$node->isArrow) {
                    return;
                }
            }
            foreach (get_object_vars($node) as $k => $v) {
                if ($k !== 'line' && (is_array($v) || $v instanceof A\Node)) {
                    $markAll($v);
                }
            }
        };
        $walk = function (mixed $node) use (&$walk, &$def, &$off, $markAll): void {
            if (is_array($node)) {
                foreach ($node as $n) {
                    $walk($n);
                }
                return;
            }
            if (!$node instanceof A\Node || $node instanceof A\FunctionDecl || $node instanceof A\ClassDecl) {
                return;
            }
            switch (true) {
                case $node instanceof A\VarVar:
                case $node instanceof A\Include_:
                case $node instanceof A\IncludeBlock:
                case $node instanceof A\IncludeUnit:
                case $node instanceof A\DynInclude:
                case $node instanceof A\DynEval:
                    $off = true;
                    return;
                case $node instanceof A\Call:
                    $fn = strtolower(ltrim($node->fallback ?? $node->name, '\\'));
                    if (in_array($fn, ['extract', 'compact', 'get_defined_vars', 'parse_str', 'mb_parse_str', 'eval'], true)) {
                        $off = true;
                        return;
                    }
                    break;
                case $node instanceof A\Closure:
                    $markAll($node); // uses (by value or reference) and an arrow function's captures
                    return;
                case $node instanceof A\Assign:
                case $node instanceof A\IncDec:
                    // $a[$k] = v defines $a; the key $k is read
                    $t = $node->target;
                    while ($t instanceof A\Index) {
                        $t = $t->base;
                    }
                    $markAll($t);
                    break;
                case $node instanceof A\AssignRef:
                    $markAll($node->target);
                    $markAll($node->source);
                    break;
                case $node instanceof A\Foreach_:
                    $markAll($node->keyVar);
                    $markAll($node->valueVar);
                    break;
                case $node instanceof A\Isset_:
                case $node instanceof A\Empty_:
                case $node instanceof A\Unset_:
                    $markAll($node);
                    return;
                case $node instanceof A\Binary && $node->op === '??':
                    $markAll($node->left);
                    break;
                case $node instanceof A\Arg:
                    if ($node->value instanceof A\Variable || $node->value instanceof A\Index || $node->value instanceof A\PropFetch
                        || $node->value instanceof A\StaticPropFetch) {
                        $markAll($node->value); // maybe a by-reference parameter
                    }
                    break;
                case $node instanceof A\ArrayItem && $node->byRef:
                    $markAll($node->value);
                    break;
                case $node instanceof A\CatchClause:
                    if ($node->var !== null) {
                        $def[$node->var] = true;
                    }
                    break;
                case $node instanceof A\Global_:
                    foreach ($node->names as $n) {
                        $def[$n] = true;
                    }
                    break;
                case $node instanceof A\StaticVar:
                    foreach ($node->vars as [$n, $_]) {
                        $def[$n] = true;
                    }
                    break;
            }
            foreach (get_object_vars($node) as $k => $v) {
                if ($k !== 'line' && (is_array($v) || $v instanceof A\Node)) {
                    $walk($v);
                }
            }
        };
        $walk($body);
        if ($off) {
            return [];
        }
        $undef = [];
        foreach ($info['vars'] as $name => $_) {
            $name = (string)$name;
            if (!isset($def[$name]) && !in_array($name, $exclude, true) && !isset($globalNames[$name])
                && !isset($info['globals'][$name]) && !isset($info['statics'][$name]) && !isset($info['refs'][$name])
                && !in_array($name, ['this', 'GLOBALS', '_SERVER', '_GET', '_POST', '_COOKIE', '_FILES', '_ENV', '_REQUEST',
                    '_SESSION', 'http_response_header', 'php_errormsg'], true)) {
                $undef[$name] = true;
            }
        }
        return $undef;
    }

    /** @return array<string, true> names any function binds with `global` (['*' => true] if $GLOBALS is used) */
    private function programGlobalNames(array $program): array
    {
        $names = [];
        $walk = function (mixed $node) use (&$walk, &$names): void {
            if (is_array($node)) {
                foreach ($node as $n) {
                    $walk($n);
                }
                return;
            }
            if (!$node instanceof A\Node) {
                return;
            }
            if ($node instanceof A\Global_) {
                foreach ($node->names as $n) {
                    $names[$n] = true;
                }
            } elseif ($node instanceof A\Variable && $node->name === 'GLOBALS') {
                $names['*'] = true;
            }
            foreach (get_object_vars($node) as $k => $v) {
                if ($k !== 'line' && (is_array($v) || $v instanceof A\Node)) {
                    $walk($v);
                }
            }
        };
        $walk($program);
        foreach ($this->classes as $ci) {
            $walk($ci->decl->methods);
        }
        return $names;
    }

    /** @return string[] variables the closure takes from the outer scope */
    private function closureCaptures(A\Closure $c): array
    {
        if (!$c->isArrow) {
            return array_map(fn (A\ClosureUse $u) => $u->name, $c->uses);
        }
        $inner = $this->collectScope($c->arrowExpr)['vars'];
        foreach ($c->params as $p) {
            unset($inner[$p->name]);
        }
        unset($inner['this']);
        return array_keys($inner);
    }

    public static function mangle(string $name): string
    {
        $out = '';
        $n = strlen($name);
        for ($i = 0; $i < $n; $i++) {
            $c = $name[$i];
            if ($c === '_') {
                $out .= '__';
            } elseif (ctype_alnum($c)) {
                $out .= $c;
            } else {
                $out .= sprintf('_x%02x', ord($c));
            }
        }
        return $out;
    }

    /** @var array<string, true> global variables used by reference (&) — boxed on the heap */
    private array $boxedGlobals = [];

    /** $rebind: the global scope itself (unset($x) there detaches $x from its references, see Unset_) */
    private function bindGlobal(string $name, bool $rebind = false): void
    {
        $c = 'g_' . self::mangle($name);
        $this->globals[$name] = true;
        if (isset($this->boxedGlobals[$name])) {
            $this->scope->vars[$name] = ['lv' => "(*$c)", 'ptr' => $c, 'local' => false, 'boxed' => true, 'rebind' => $rebind,
                'holder' => 'gh_' . self::mangle($name)];
            return;
        }
        $this->scope->vars[$name] = ['lv' => $c, 'ptr' => "&$c", 'local' => false];
    }

    /** Boxed local variable for references: Value *v_x = phpn_box() */
    private function bindBoxed(string $name): string
    {
        $c = 'v_' . self::mangle($name);
        $this->scope->vars[$name] = ['lv' => "(*$c)", 'ptr' => $c, 'local' => false, 'boxed' => true, 'rebind' => true];
        return $c;
    }

    /** declaration line for a name returned by bindFunctionScope */
    private function declLine(string $c): string
    {
        $typed = $this->typedDecl($c);
        if ($typed !== null) {
            return $typed;
        }
        if (str_starts_with($c, 'sb:')) {
            // a static variable used by reference: a pointer to its box
            [, $p, $st] = explode(':', $c);
            return "Value *$p = phpn_static_box(&$st);";
        }
        if (str_starts_with($c, 'rh:')) {
            // a by-reference parameter that `$p = &...` rebinds: the binding it holds (released at the end of the scope)
            $c = substr($c, 3);
            foreach ($this->scope->vars as $name => $v) {
                if (($v['boxed'] ?? false) && $v['ptr'] === $c) {
                    $this->scope->vars[$name]['holder'] = "rh_$c";
                }
            }
            return "Value *rh_$c __attribute__((cleanup(phpn_ref_release))) = NULL;";
        }
        foreach ($this->scope->vars as $name => $v) {
            if (($v['boxed'] ?? false) && $v['ptr'] === $c) {
                // the variable's binding (its own box at first) is counted in the box (PBox::rc) and released
                // when it is rebound, unset or goes out of scope: an array element that is a reference to it stops
                // being one when its array is copied after that, as in PHP
                $this->scope->vars[$name]['holder'] = "rh_$c";
                return "Value *$c = phpn_box(); Value *rh_$c __attribute__((cleanup(phpn_ref_release))) = $c;";
            }
        }
        return "Value $c = PHPN_NULL;";
    }

    /** Variables used by reference (across all functions/methods/closures) — computed up front for globals */
    private function prepassRefs(array $program): void
    {
        // generator functions with by-reference parameters: the variables passed to them are boxed (collectScope), so
        // the generator can keep the reference after the call returns
        $gens = function (mixed $node) use (&$gens): void {
            if (is_array($node)) {
                array_walk($node, $gens);
                return;
            }
            if (!$node instanceof A\Node) {
                return;
            }
            if ($node instanceof A\FunctionDecl && self::containsYield($node->body)) {
                foreach ($node->params as $i => $p) {
                    if ($p->byRef && !$p->variadic) {
                        $this->genRefParams[strtolower(ltrim($node->name, '\\'))][$i] = true;
                    }
                }
            }
            if ($node instanceof A\MethodDecl && $node->body !== null && self::containsYield($node->body)) {
                foreach ($node->params as $i => $p) {
                    if ($p->byRef && !$p->variadic) {
                        $this->genMethodRefParams[strtolower($node->name)][$i] = true;
                    }
                }
            }
            if ($node instanceof A\Closure && !$node->isArrow && self::containsYield($node->body)) {
                foreach ($node->params as $i => $p) {
                    if ($p->byRef && !$p->variadic) {
                        $this->genClosureRefPos[$i] = true;
                    }
                }
            }
            foreach (get_object_vars($node) as $k => $v) {
                if ($k !== 'line' && (is_array($v) || $v instanceof A\Node)) {
                    $gens($v);
                }
            }
        };
        $gens($program);
        $main = $this->collectScope($program);
        foreach ($main['refs'] as $n => $_) {
            $this->boxedGlobals[$n] = true;
        }
        $walk = function (mixed $node) use (&$walk): void {
            if (is_array($node)) {
                array_walk($node, $walk);
                return;
            }
            if (!$node instanceof A\Node) {
                return;
            }
            $body = null;
            if ($node instanceof A\FunctionDecl || $node instanceof A\MethodDecl) {
                $body = $node->body;
                if ($node instanceof A\FunctionDecl) { // 'f' called by name: $f($x) passes $x by reference
                    foreach ($node->params as $i => $p) {
                        if ($p->byRef && !$p->variadic) {
                            $this->closureRefPos[$i] = true;
                        }
                    }
                }
            } elseif ($node instanceof A\Closure && !$node->isArrow) {
                $body = $node->body;
                foreach ($node->params as $i => $p) {
                    if ($p->byRef) {
                        $this->closureRefPos[$i] = true;
                    }
                }
            }
            if ($body !== null) {
                $info = $this->collectScope($body);
                foreach ($info['refs'] as $n => $_) {
                    if (isset($info['globals'][$n])) {
                        $this->boxedGlobals[$n] = true;
                    }
                }
            }
            foreach (get_object_vars($node) as $k => $v) {
                if (is_array($v) || $v instanceof A\Node) {
                    $walk($v);
                }
            }
        };
        $walk($program);
    }

    /** @var array<string, true> use (&$x) variables of the current closure */
    private array $closureByRef = [];
    /** collectScope() of a by-reference generator's body: the variables it yields are boxed */
    private bool $yieldRefs = false;
    /** @var array<string, array<int, true>> generator methods (by lower-case name, any class) => by-reference parameter positions */
    private array $genMethodRefParams = [];
    /** @var array<int, true> by-reference parameter positions of generator closures */
    private array $genClosureRefPos = [];
    /** @var array<string, array<int, true>> generator functions => their by-reference parameter positions */
    private array $genRefParams = [];

    /** @var array<int, true> positions that are by-reference parameters in some closure, function or by-reference
     * builtin called by name ([-1]: from this position on, every argument) — a call through a value passes them as T_REF */
    private array $closureRefPos = [];

    /**
     * $boxed: the variable is used by reference (`$r = &$s`, `$s = &$x`, passed to a generator's by-reference parameter):
     * the static storage holds a reference to a box (phpn_static_box()) and the function binds a local pointer to it, so
     * references share it and `$s = &$x` rebinds the variable for this call only, as in PHP. Returns the C names
     * bindFunctionScope() declares for it.
     */
    private function bindStatic(string $name, string $fnKey, bool $boxed = false): array
    {
        $c = 's_' . self::mangle($fnKey) . '_' . self::mangle($name);
        $this->fnStatics[$fnKey][$name] = $c;
        $this->staticDecls[$c] = "static Value $c;\nstatic bool {$c}_init;";
        $this->gcRoots[] = $c;
        if ($boxed) {
            $p = 'sv' . substr($c, 1);
            $this->scope->vars[$name] = ['lv' => "(*$p)", 'ptr' => $p, 'local' => false, 'boxed' => true, 'rebind' => true, 'static' => $c];
            return ["sb:$p:$c", "rh:$p"];
        }
        $this->scope->vars[$name] = ['lv' => $c, 'ptr' => "&$c", 'local' => false, 'static' => $c];
        return [];
    }

    private function bindLocal(string $name): string
    {
        $c = 'v_' . self::mangle($name);
        $this->scope->vars[$name] = ['lv' => $c, 'ptr' => "&$c", 'local' => true];
        return $c;
    }

    private function bindRefParam(string $name): string
    {
        $c = 'v_' . self::mangle($name);
        // a pointer to the caller's variable; `$x = &$other` re-points it, like a boxed variable
        $this->scope->vars[$name] = ['lv' => "(*$c)", 'ptr' => $c, 'local' => false, 'boxed' => true, 'rebind' => true];
        return $c;
    }

    /* ======================= functions ======================= */

    private function fnCName(string $lc): string
    {
        return 'f_' . self::mangle($lc);
    }

    private function genFunction(string $lc, A\FunctionDecl $fn): void
    {
        $cname = $this->fnCName($lc);
        $this->scope = new Scope('func', $fn->name);
        $this->liveTemps = [];
        $this->scope->where = $fn->name . '()';
        $this->tryStack = [];
        $this->includeStack = [];
        $this->loops = [];
        $params = [];
        $seen = [];
        foreach ($fn->params as $i => $p) {
            if (isset($seen[$p->name])) {
                $this->error("Redefinition of parameter \${$p->name}", $p);
            }
            $seen[$p->name] = true;
            if ($p->variadic && $i !== count($fn->params) - 1) {
                $this->error('Only the last parameter can be variadic', $p);
            }
        }
        if (self::isArgvFunction($fn)) {
            $this->genArgvFunction($lc, $fn, $cname);
            return;
        }
        foreach ($fn->params as $p) {
            $params[] = $p->byRef ? 'Value *' . $this->bindRefParam($p->name) : 'Value ' . $this->bindLocal($p->name);
        }
        $locals = $this->bindFunctionScope($fn->body, $lc, array_keys($seen));
        $this->scope->paramClasses = $this->stableParamClasses($fn->params, $fn->body);
        $this->inferTypes($fn->params, $fn->body, "fn:$lc");
        $typedParams = $this->typedParamsBegin($fn->params, $params);

        $sig = "static Value $cname(" . ($params ? implode(', ', $params) : 'void') . ')';
        $this->protos[] = "$sig;";
        $this->out = [];
        $this->indent = 1;
        foreach ($locals as $c) {
            $this->emit($this->declLine($c));
        }
        $this->emitFrame($fn->name, params: $fn->params);
        $this->emitDeprecated($fn->attrs, 'Function ' . ltrim($fn->name, '\\') . '()');
        $this->emitParamChecks($fn->params, $fn->name, $fn);
        $this->typedParamsEnd($typedParams);
        $this->setReturnType($fn->returnType, $fn->name, $fn);
        if (self::containsYield($fn->body)) {
            $gb = 'gb_' . self::mangle($lc);
            // a by-reference parameter: the generator gets a reference to the caller's storage (phpn_gen_refarg)
            $vals = array_map(fn ($p) => $p->byRef ? 'phpn_gen_refarg(v_' . self::mangle($p->name) . ')' : $this->var($p->name), $fn->params);
            $this->out = array_values(array_filter($this->out, fn ($l) => !preg_match('/^\s*Value v_\w+ = PHPN_NULL;$/', $l)));
            $new = $this->genFin("phpn_gen_new($gb, " . count($vals) . ', ' . $this->valueArray($vals) . ', PHPN_NULL, NULL, NULL)', $fn->body);
            $this->emit('return ' . ($fn->byRefReturn ? "phpn_gen_by_ref($new)" : $new) . ';');
            $this->defs[] = "$sig {\n" . implode("\n", $this->out) . "\n}\n";
            $this->genGeneratorBody($gb, $fn->params, $fn->body, null, false, false, [], $fn->name, $fn->name . '()', null, $fn->byRefReturn);
            $this->genFunctionWrapper($lc, $fn, $cname);
            return;
        }
        $this->escapeIfTry($fn->body, []);
        $this->ownBegin($fn->params, $fn->body);
        $this->stmts($fn->body);
        $this->emitOwnReturn();
        $this->emit($this->implicitReturn());
        $this->defs[] = "$sig {\n" . implode("\n", $this->out) . "\n}\n";

        $this->genFunctionWrapper($lc, $fn, $cname);
    }

    /**
     * A function that calls func_get_args()/func_num_args()/func_get_arg() or has a variadic by-reference parameter
     * is compiled like a method: it receives argc/argv (all the arguments the caller passed) and binds its parameters
     * from them. Direct calls pass an argument array.
     */
    private static function isArgvFunction(A\FunctionDecl $fn): bool
    {
        if (self::$argvAll && !self::containsYield($fn->body)) {
            return true;
        }
        foreach ($fn->params as $p) {
            if ($p->variadic && $p->byRef) {
                return true;
            }
        }
        return self::usesFuncArgs($fn->body);
    }

    /** whether $body (not counting nested functions/closures/classes) calls func_get_args() & co. */
    private static function usesFuncArgs(mixed $node): bool
    {
        if (is_array($node)) {
            foreach ($node as $n) {
                if (self::usesFuncArgs($n)) {
                    return true;
                }
            }
            return false;
        }
        if (!$node instanceof A\Node || $node instanceof A\Closure || $node instanceof A\FunctionDecl || $node instanceof A\ClassDecl) {
            return false;
        }
        if ($node instanceof A\Call && in_array(strtolower(ltrim($node->fallback ?? $node->name, '\\')), ['func_get_args', 'func_num_args', 'func_get_arg'], true)) {
            return true;
        }
        foreach (get_object_vars($node) as $v) {
            if ((is_array($v) || $v instanceof A\Node) && self::usesFuncArgs($v)) {
                return true;
            }
        }
        return false;
    }

    private function genArgvFunction(string $lc, A\FunctionDecl $fn, string $cname): void
    {
        $sig = "static Value $cname(int argc, Value *argv)";
        $this->protos[] = "$sig;";
        $this->out = [];
        $this->indent = 1;
        $this->emitFrame($fn->name, args: true, params: $fn->params);
        $this->emitDeprecated($fn->attrs, 'Function ' . ltrim($fn->name, '\\') . '()');
        [$checks, $args] = $this->dynamicParams($fn->name, $fn->params, true, decl: $fn);
        foreach (explode("\n", rtrim($checks)) as $line) {
            $this->out[] = $line;
        }
        $names = [];
        foreach ($fn->params as $i => $p) {
            $names[] = $p->name;
            if ($p->byRef && !$p->variadic) {
                $this->emit('Value *' . $this->bindRefParam($p->name) . " = {$args[$i]};");
            } else {
                $this->emit('Value ' . $this->bindLocal($p->name) . " = {$args[$i]};");
            }
        }
        $this->emitVariadicRefWriteback($fn->params);
        $this->scope->argvParams = $fn->params;
        $this->emitParamChecks($fn->params, $fn->name, $fn);
        $this->setReturnType($fn->returnType, $fn->name, $fn);
        if (self::containsYield($fn->body)) {
            $this->error('func_get_args() and variadic by-reference parameters are not supported in generators yet', $fn);
        }
        $locals = $this->bindFunctionScope($fn->body, $lc, $names);
        $this->scope->paramClasses = $this->stableParamClasses($fn->params, $fn->body);
        $this->inferTypes($fn->params, $fn->body, "fn:$lc");
        $this->typedParamsAlias($fn->params);
        foreach ($locals as $l) {
            $this->emit($this->declLine($l));
        }
        $this->escapeIfTry($fn->body, $names);
        $this->ownBegin($fn->params, $fn->body);
        $this->stmts($fn->body);
        $this->emitOwnReturn();
        $this->emit($this->implicitReturn());
        $this->defs[] = "$sig {\n" . implode("\n", $this->out) . "\n}\n";
        $this->scope = new Scope('func', $lc);
        $w = 'fw_' . self::mangle($lc);
        $this->fnParams[$w] = [$fn->name, $fn->params];
        $this->fnKeyOf[$w] = $lc;
        $wsig = "static Value $w(PClosure *self_, int argc, Value *argv)";
        $this->protos[] = "$wsig;";
        $this->defs[] = "$wsig {\n    (void)self_;\n    return $cname(argc, argv);\n}\n";
    }

    /**
     * `&...$vars`: the parameter is an array of copies of the arguments; when the function returns, the elements are
     * written back to the caller's variables (a cleanup handler on a local; not when an exception leaves the function)
     * @param A\Param[] $params
     */
    private function emitVariadicRefWriteback(array $params): void
    {
        foreach ($params as $i => $p) {
            if ($p->variadic && $p->byRef) {
                $t = $this->tmp();
                $this->emit("PhpnVarRefs $t __attribute__((cleanup(phpn_varrefs_writeback))) = { " . $this->var($p->name, 'ptr') . ", argc, argv, $i };");
                $this->emit("(void)$t;");
            }
        }
    }

    /** func_get_args() / func_num_args() / func_get_arg() in a function compiled with argc/argv */
    private function funcArgsCall(string $lc, A\Call $e): string
    {
        $params = $this->scope->argvParams;
        if ($params === null) {
            if ($this->scope->kind === 'main') { // PHP: an Error when the call runs
                $msg = $lc === 'func_num_args' ? "$lc() must be called from a function context" : "$lc() cannot be called from the global scope";
                return '(phpn_throwf(&cls_Error, "%s", ' . $this->cStr($msg) . '), phpn_null())';
            }
            $this->error("$lc() is not supported here", $e);
        }
        if ($lc === 'func_num_args') {
            return 'phpn_int(argc)';
        }
        $np = 0;
        $t = $this->tmp();
        $code = "({ Value $t = phpn_arr(argc > 0 ? argc : 1); ";
        foreach ($params as $i => $p) {
            if ($p->variadic) {
                break;
            }
            $code .= "if (argc > $i) phpn_lit_push(&$t, phpn_copy(" . $this->var($p->name) . ')); ';
            $np = $i + 1;
        }
        $code .= "for (int i_ = $np; i_ < argc; i_++) phpn_lit_push(&$t, phpn_copy(phpn_deref(argv[i_]))); $t; })";
        if ($lc === 'func_get_args') {
            return $code;
        }
        if (count($e->args) !== 1) {
            $this->error('func_get_arg() expects exactly 1 argument, ' . count($e->args) . ' given', $e);
        }
        return 'phpn_func_get_arg(' . $code . ', ' . $this->expr($e->args[0]->value) . ')';
    }

    private function genFunctionStub(string $lc, A\FunctionDecl $fn, string $why, int $np, int $nd): void
    {
        $cname = $this->fnCName($lc);
        $w = 'fw_' . self::mangle($lc);
        foreach (['protos' => $np, 'defs' => $nd] as $list => $from) {
            for ($i = count($this->$list) - 1; $i >= $from; $i--) {
                if (str_starts_with($this->$list[$i], "static Value $cname(") || str_starts_with($this->$list[$i], "static Value $w(")) {
                    array_splice($this->$list, $i, 1);
                }
            }
        }
        $params = [];
        $voids = '';
        foreach ($fn->params as $i => $p) {
            $params[] = ($p->byRef && !$p->variadic ? 'Value *' : 'Value ') . "a$i";
            $voids .= "(void)a$i; ";
        }
        if (self::isArgvFunction($fn)) {
            $params = ['int argc', 'Value *argv'];
            $voids = '(void)argc; (void)argv; ';
        }
        $this->stubbed[] = "{$fn->name}(): $why";
        $throw = 'phpn_throwf(&cls_Error, "%s", ' . $this->cStr("{$fn->name}() cannot be used in a phpn build: $why") . ');';
        $sig = "static Value $cname(" . ($params ? implode(', ', $params) : 'void') . ')';
        $wsig = "static Value $w(PClosure *self_, int argc, Value *argv)";
        $this->protos[] = "$sig;";
        $this->protos[] = "$wsig;";
        $this->defs[] = "$sig {\n    $voids$throw\n    return phpn_null();\n}\n";
        $this->defs[] = "$wsig {\n    (void)self_; (void)argc; (void)argv;\n    $throw\n    return phpn_null();\n}\n";
    }

    private function genFunctionWrapper(string $lc, A\FunctionDecl $fn, string $cname): void
    {
        // wrapper for dynamic calls (array_map('name', ...), call_user_func, ...)
        $this->scope = new Scope('func', $lc);
        $w = 'fw_' . self::mangle($lc);
        $this->fnParams[$w] = [$fn->name, $fn->params];
        $this->fnKeyOf[$w] = $lc;
        $wsig = "static Value $w(PClosure *self_, int argc, Value *argv)";
        $this->protos[] = "$wsig;";
        [$checks, $args] = $this->dynamicParams($fn->name, $fn->params, true, false, $fn);
        // (the arguments in order: by-reference parameters given values warn from left to right, as in PHP)
        $binds = '';
        foreach ($args as $i => $a) {
            $binds .= "    __auto_type a{$i}_ = $a;\n";
            $args[$i] = "a{$i}_";
        }
        $this->defs[] = "$wsig {\n    (void)self_;\n$checks$binds    return $cname(" . implode(', ', $args) . ");\n}\n";
    }

    /** @return string[] names of C local variables */
    private function bindFunctionScope(mixed $body, string $fnKey, array $exclude): array
    {
        $info = $this->collectScope($body);
        $this->scope->undef = $this->undefinedReads($body, $exclude, $info);
        foreach ($info['globals'] as $name => $_) {
            $this->bindGlobal($name);
        }
        foreach ($info['statics'] as $name => $_) {
            if (isset($this->scope->vars[$name]) && in_array($name, $exclude, true)) {
                $this->error("Duplicate declaration of static variable \$$name");
            }
            $staticLocals[] = $this->bindStatic($name, $fnKey, isset($info['refs'][$name]));
        }
        $locals = array_merge(...($staticLocals ?? [[]]));
        foreach ($info['vars'] as $name => $_) {
            if (in_array($name, $exclude, true) || isset($info['globals'][$name]) || isset($info['statics'][$name])) {
                continue;
            }
            $locals[] = isset($info['refs'][$name]) ? $this->bindBoxed($name) : $this->bindLocal($name);
        }
        foreach ($info['refs'] as $name => $_) {
            $v = $this->scope->vars[$name] ?? null;
            if ($v !== null && in_array($name, $exclude, true) && ($v['boxed'] ?? false) && ($v['rebind'] ?? false)
                && !isset($v['holder']) && preg_match('/^v_\w+$/', $v['ptr'])) {
                $locals[] = 'rh:' . $v['ptr'];
            }
        }
        return $locals;
    }

    /**
     * Code that extracts parameters from argc/argv (for closures and wrappers).
     * @param A\Param[] $params
     * @return array{0: string, 1: string[]} [check code, argument expressions]
     */
    /** parameter types whose values need no copy (phpn_copy() only counts array references) */
    private const PARAM_FAST_TAGS = ['int' => 'T_INT', 'float' => 'T_FLOAT', 'string' => 'T_STRING', 'bool' => 'T_BOOL'];

    private function dynamicParams(string $displayName, array $params, bool $allowRef, bool $framed = true, ?A\Node $decl = null): array
    {
        $required = 0;
        foreach ($params as $i => $p) {
            if ($p->default === null && !$p->variadic) {
                $required = $i + 1;
            }
        }
        // -2: every parameter is required ("exactly N expected" in the error)
        $exact = $params !== [] && $required === count($params) && !end($params)->variadic;
        if ($decl !== null && $decl->line && $required > 0) {
            // "Too few arguments" is thrown in the function (its line, its frame in the trace), as in PHP
            $fi = 'NULL';
            if (!$framed) {
                $fi = '&fi_' . count($this->typeDefs);
                $this->typeDefs[] = 'static const PFnInfo ' . substr($fi, 1) . ' = {' . $this->cStr($displayName) . ', NULL, "->"};';
            }
            $code = "    phpn_argc_check_at($fi, " . $this->cStr($displayName) . ", argc, $required, " . ($exact ? -2 : -1) . ', '
                . self::loc($decl->fileIdx, $decl->line) . ");\n";
        } else {
            $code = '    phpn_argc_check(' . $this->cStr($displayName) . ", argc, $required, " . ($exact ? -2 : -1) . ");\n";
        }
        $args = [];
        foreach ($params as $i => $p) {
            if ($p->variadic) {
                $t = $this->tmp();
                $code .= "    Value $t = phpn_arr(8);\n    for (int i_ = $i; i_ < argc; i_++) phpn_variadic_push(&$t, " . ($p->byRef ? 'phpn_deref(argv[i_])' : 'argv[i_]') . ");\n";
                $args[] = $t;
                continue;
            }
            if ($p->byRef) {
                if ($p->default === null || $p->default instanceof A\NullLit) {
                    $args[] = "phpn_ref_arg_w(argc, argv, $i, " . $this->cStr($displayName) . ', ' . $this->cStr($p->name) . ', ' . ($framed ? 1 : 0) . ')';
                } else {
                    // an omitted (or skipped by name) by-reference parameter starts as its default value
                    $r = $this->tmp();
                    $args[] = "({ Value *$r = phpn_ref_arg(argc, argv, $i); if (argc <= $i || {$r}->t == T_UNDEF) *$r = "
                        . $this->constExpr($p->default) . "; $r; })";
                }
                continue;
            }
            $def = $p->default !== null ? $this->constExpr($p->default) : 'PHPN_NULL';
            // T_UNDEF: parameter skipped with named arguments -> default value
            $arg = "(argc > $i && argv[$i].t != T_UNDEF ? phpn_copy(phpn_deref(argv[$i])) : $def)";
            // a parameter declared with one scalar type: an argument of exactly that type is taken as it is (the
            // type check that follows then passes at once)
            $tag = $p->type !== null ? (self::PARAM_FAST_TAGS[strtolower(ltrim($p->type, '\\'))] ?? null) : null;
            if ($tag !== null) {
                $arg = "(argc > $i && argv[$i].t == $tag ? argv[$i] : $arg)";
            }
            $args[] = $arg;
        }
        return [$code, $args];
    }

    /** Default values must be constant expressions */
    private function constExpr(A\Expr $e, bool $allowNew = true): string
    {
        $bad = null;
        $walk = function (mixed $n) use (&$walk, &$bad, $allowNew): void {
            if (is_array($n)) {
                array_walk($n, $walk);
                return;
            }
            if ($n instanceof A\New_ && !$allowNew && $bad === null) {
                $this->error('New expressions are not supported in this context', $n);
            }
            if ($n instanceof A\FirstClassCallable && $n->call instanceof A\CallValue && $n->call->pfa === null) {
                $c = $n->call->callee;
                $this->error($c instanceof A\IntLit || $c instanceof A\FloatLit || $c instanceof A\BoolLit || $c instanceof A\NullLit
                    ? 'Illegal function name' : 'Cannot use dynamic function name in constant expression', $n);
            }
            if ($n instanceof A\ClassConstFetch && !is_string($n->class)) {
                $this->error(strtolower($n->name) === 'class' ? '(expression)::class cannot be used in constant expressions'
                    : 'Dynamic class names are not allowed in compile-time class constant references', $n);
            }
            if (($n instanceof A\ClassConstFetch || $n instanceof A\StaticCall) && is_string($n->class) && strtolower(ltrim($n->class, '\\')) === 'static') {
                $this->error($n instanceof A\StaticCall ? '"static" is not allowed in compile-time constants'
                    : (strtolower($n->name) === 'class' ? 'static::class cannot be used for compile-time class name resolution'
                    : '"static::" is not allowed in compile-time constants'), $n);
            }
            if (!$allowNew && $n instanceof A\Cast && $n->type === 'object') { // a global constant may hold an object
                $this->error('Object casts are not supported in this context', $n);
            }
            if ($n instanceof A\ArrayLit && in_array(null, $n->items, true)) {
                $this->error('Cannot use empty array elements in arrays', $n);
            }
            // PHP 8.5: static closures and first-class callables of named functions/methods
            if ($n instanceof A\Closure && !$n->isArrow && $n->pfa === null) {
                if (!$n->isStatic) {
                    $this->error('Closures in constant expressions must be static', $n);
                }
                if ($n->uses) {
                    $this->error('Cannot use(...) variables in constant expression', $n);
                }
                return;
            }
            if ($n instanceof A\FirstClassCallable && ($n->call instanceof A\Call || $n->call instanceof A\StaticCall)
                && is_string($n->call->name) && ($n->call instanceof A\Call || is_string($n->call->class))) {
                return;
            }
            if ($n instanceof A\Variable || $n instanceof A\Call || $n instanceof A\CallValue || $n instanceof A\Assign
                || $n instanceof A\IncDec || $n instanceof A\Closure) {
                $bad = $n;
                return;
            }
            if ($n instanceof A\Node) {
                foreach (get_object_vars($n) as $k => $v) {
                    if ($k !== 'line') {
                        $walk($v);
                    }
                }
            }
        };
        $walk($e);
        if ($bad) {
            $this->error('Constant expression contains invalid operations', $bad);
        }
        return $this->expr($e);
    }

    /* ======================= helpers ======================= */

    private function emit(string $line): void
    {
        $this->out[] = str_repeat('    ', $this->indent) . $line;
    }

    /** `#line N "file.php"` (phpn debug only): the following C lines belong to this PHP statement */
    private function emitLineDirective(A\Node $n): void
    {
        if ($n->line > 0) {
            $this->out[] = '#line ' . $n->line . ' ' . $this->cStr($this->files[$n->fileIdx] ?? $this->file);
        }
    }

    private function tmp(): string
    {
        return '_t' . (++$this->tmpN);
    }

    /** C string literal (all unsafe bytes as octal escapes) */
    private function cStr(string $s): string
    {
        $out = '"';
        $n = strlen($s);
        for ($i = 0; $i < $n; $i++) {
            $c = $s[$i];
            $o = ord($c);
            if ($o >= 32 && $o < 127 && $c !== '"' && $c !== '\\' && $c !== '?') {
                $out .= $c;
            } else {
                $out .= sprintf('\\%03o', $o);
            }
        }
        return $out . '"';
    }

    private function strConst(string $s): string
    {
        if (!isset($this->strConsts[$s])) {
            $this->strConsts[$s] = count($this->strConsts);
        }
        return 'K[' . $this->strConsts[$s] . ']';
    }

    /**
     * A constant string array key that stays a string key ("12" would become the integer key 12): returns
     * "K[i], KH[i]" for the phpn_*_k fast paths, which probe a hash array with the precomputed hash.
     */
    private function keyConst(?A\Expr $k): ?string
    {
        if (!$k instanceof A\StrLit || preg_match('/^\s*[+-]?[0-9]/', $k->value)) {
            return null;
        }
        $c = $this->strConst($k->value);
        $i = (int)substr($c, 2, -1);
        $this->keyHashes[$i] = true;
        return "$c, KH[$i]";
    }

    private function var(string $name, string $form = 'lv'): string
    {
        if ($name === 'this') {
            if ($form !== 'lv') {
                $this->error('Cannot re-assign $this');
            }
            if ($this->scope->thisC === null) {
                return '(*phpn_no_this())'; // an Error when it runs, as in PHP
            }
            return $this->scope->thisC;
        }
        if (!isset($this->scope->vars[$name])) {
            // collectScope should have found all variables
            $this->error("Internal error: unknown variable \$$name");
        }
        if (isset($this->scope->kinds[$name])) {
            if ($form !== 'lv') {
                throw new TypedEscape($this->scope->typeKey, $name);
            }
            $c = $this->scope->vars[$name]['lv'];
            return match ($this->scope->kinds[$name]) {
                'i' => "phpn_int($c)",
                'f' => "phpn_float($c)",
                default => $c,
            };
        }
        return $this->scope->vars[$name][$form];
    }

    private static function isWritable(A\Expr $e): bool
    {
        return $e instanceof A\Variable || $e instanceof A\Index || ($e instanceof A\PropFetch && !$e->nullsafe)
            || $e instanceof A\StaticPropFetch || $e instanceof A\VarVar;
    }

    private static function isLiteral(A\Expr $e): bool
    {
        return $e instanceof A\IntLit || $e instanceof A\FloatLit || $e instanceof A\StrLit
            || $e instanceof A\BoolLit || $e instanceof A\NullLit || $e instanceof A\ConstFetch;
    }

    /** Whether the expression is side-effect free (evaluation order does not matter) */
    private static function isPure(?A\Expr $e): bool
    {
        if ($e === null || self::isLiteral($e) || $e instanceof A\Variable) {
            return true;
        }
        return match (true) {
            // reading an element or a property can run code (offsetGet(), __get(), a get hook, a lazy object's
            // initializer) or warn (an undefined key or property): `$a->x + $b->y` reads $a->x first
            $e instanceof A\Index, $e instanceof A\PropFetch => false,
            $e instanceof A\StaticPropFetch, $e instanceof A\ClassConstFetch => is_string($e->class),
            $e instanceof A\Instanceof_ => self::isPure($e->expr),
            // `/ % << >>` may throw (division by zero, negative shift) — order matters
            $e instanceof A\Binary => self::isPure($e->left) && self::isPure($e->right)
                && (!in_array($e->op, ['/', '%', '<<', '>>'], true)
                    || ($e->right instanceof A\IntLit && $e->right->value > 0) || ($e->right instanceof A\FloatLit && $e->right->value != 0)),
            $e instanceof A\Unary, $e instanceof A\Cast => self::isPure($e->expr),
            $e instanceof A\Interp => array_reduce($e->parts, fn ($c, $p) => $c && self::isPure($p), true),
            $e instanceof A\Ternary => self::isPure($e->cond) && self::isPure($e->then) && self::isPure($e->else),
            $e instanceof A\ArrayLit => array_reduce($e->items, fn ($c, $i) => $c && ($i === null || (self::isPure($i->key) && self::isPure($i->value))), true),
            default => false,
        };
    }

    /** Expressions that may share an array value (rc++ for copy-on-write) */
    private static function needsCopy(A\Expr $e): bool
    {
        return $e instanceof A\Variable || $e instanceof A\Index || $e instanceof A\Assign || $e instanceof A\Ternary
            || $e instanceof A\Match_ || $e instanceof A\Cast || ($e instanceof A\Binary && $e->op === '??')
            || $e instanceof A\PropFetch || $e instanceof A\StaticPropFetch || $e instanceof A\ClassConstFetch;
    }

    private function copyExpr(A\Expr $e): string
    {
        $c = $this->expr($e);
        return self::needsCopy($e) ? "phpn_copy($c)" : $c;
    }

    /**
     * PHP evaluates left to right; in C the order of argument evaluation is unspecified.
     * If an expression has side effects, values are stored in temporaries.
     * @param A\Expr[] $exprs
     * @param string[] $cexprs
     * @return array{0: string, 1: string[]}
     */
    private function ordered(array $exprs, array $cexprs): array
    {
        $impure = false;
        foreach ($exprs as $e) {
            if (!self::isPure($e)) {
                $impure = true;
                break;
            }
        }
        if (!$impure || count($exprs) < 2) {
            return ['', $cexprs];
        }
        $pre = '';
        $out = [];
        foreach ($exprs as $i => $e) {
            if (self::isLiteral($e)) {
                $out[] = $cexprs[$i];
                continue;
            }
            $t = $this->tmp();
            $pre .= "Value $t = {$cexprs[$i]}; ";
            $out[] = $t;
        }
        return [$pre, $out];
    }

    private static function wrap(string $pre, string $expr): string
    {
        return $pre === '' ? $expr : "({ $pre$expr; })";
    }

    private function valueArray(array $cexprs): string
    {
        return $cexprs === [] ? 'NULL' : '(Value[]){' . implode(', ', $cexprs) . '}';
    }

    /* ======================= statements ======================= */

    /** a class of the program declares __destruct (CLS_EAGER_DTOR) */
    private ?bool $hasDtor = null;

    /**
     * The program (not lib/) has a generator that can stop at a yield inside a try with finally, or uses Fiber and has
     * a finally block: a generator or fiber dropped while it is suspended there runs its pending finally blocks (as
     * PHP's destructor of a Generator or Fiber does), which the __destruct machinery decides (runtime/gc.c).
     */
    private bool $finGen = false;
    private bool $anyFinally = false;

    private function scanFinally(array $program): void
    {
        $lib = dirname(__DIR__, 2) . '/lib/';
        $walk = function (mixed $node) use (&$walk, $lib): void {
            if (is_array($node)) {
                foreach ($node as $n) {
                    $walk($n);
                }
                return;
            }
            if (!$node instanceof A\Node) {
                return;
            }
            if ($node instanceof A\Try_ && $node->finally !== null
                && !str_starts_with((string)($this->files[$node->fileIdx] ?? ''), $lib)) {
                $this->anyFinally = true;
                if (self::yieldInFinallyTry($node)) {
                    $this->finGen = true;
                }
            }
            foreach (get_object_vars($node) as $k => $v) {
                if ($k !== 'line' && (is_array($v) || $v instanceof A\Node)) {
                    $walk($v);
                }
            }
        };
        $walk($program);
    }

    /** a try with finally whose try block or catch blocks (of the same function) yield */
    private static function yieldInFinallyTry(A\Try_ $t): bool
    {
        if ($t->finally === null) {
            return false;
        }
        if (self::containsYield($t->body)) {
            return true;
        }
        foreach ($t->catches as $c) {
            if (self::containsYield($c->body)) {
                return true;
            }
        }
        return false;
    }

    /** the function body has a try with finally that yields (its generator registers for finalization) */
    private static function bodyYieldsInFinally(mixed $node): bool
    {
        if (is_array($node)) {
            foreach ($node as $n) {
                if (self::bodyYieldsInFinally($n)) {
                    return true;
                }
            }
            return false;
        }
        if (!$node instanceof A\Node || $node instanceof A\Closure || $node instanceof A\FunctionDecl || $node instanceof A\ClassDecl) {
            return false;
        }
        if ($node instanceof A\Try_ && self::yieldInFinallyTry($node)) {
            return true;
        }
        foreach (get_object_vars($node) as $k => $v) {
            if ((is_array($v) || $v instanceof A\Node) && self::bodyYieldsInFinally($v)) {
                return true;
            }
        }
        return false;
    }

    /** phpn_gen_new(...) of a generator function with a finally block it can stop in: registered for finalization */
    private function genFin(string $new, array $body): string
    {
        return $this->programHasDestructor() && self::bodyYieldsInFinally($body) ? "phpn_gen_fin($new)" : $new;
    }

    private function programHasDestructor(): bool
    {
        if ($this->hasDtor !== null) {
            return $this->hasDtor;
        }
        $this->hasDtor = false;
        if ($this->finGen || ($this->anyFinally && in_array('fiber', $this->modules, true))) {
            return $this->hasDtor = true;
        }
        foreach ($this->classes as $c) {
            $d = $c->methods['__destruct'] ?? null;
            if ($d && !$d['abstract'] && !str_starts_with((string)($this->files[$d['node']->fileIdx] ?? ''), dirname(__DIR__, 2) . '/lib/')) {
                return $this->hasDtor = true;
            }
        }
        return false;
    }

    /** C words of the hidden temporaries alive at the statements being generated (the array a foreach iterates...) */
    private array $liveTemps = [];

    /**
     * What the frame of the function being generated holds alive at a statement, as C words for a __destruct check
     * (PHPN_LIVE_CHECK(), runtime/gc.c: the frame's other words are stale copies there): its variables, $this, the
     * closure or generator, the hidden temporaries ($liveTemps). Empty in the main scope (its variables are roots).
     */
    private function liveWords(): string
    {
        $w = [];
        $main = $this->scope->kind === 'main';
        foreach ($this->scope->vars as $name => $v) {
            $k = $this->scope->kinds[$name] ?? null;
            if ($k === 'i' || $k === 'f' || isset($v['static'])) {
                continue;
            }
            if ($v['boxed'] ?? false) {
                if (!$main && preg_match('/^\w+$/', $v['ptr'])) {
                    $w[] = '(uintptr_t)' . $v['ptr'];
                }
            } elseif (($v['local'] ?? false) || ($main && $k !== null)) {
                $w[] = '(uintptr_t)' . $v['lv'] . '.p';
            }
        }
        $t = $this->scope->thisC;
        if ($t === 'this_') {
            $w[] = '(uintptr_t)this_.p';
        }
        if ($this->scope->kind === 'closure') {
            $w[] = '(uintptr_t)self_';
        }
        if ($this->scope->isGenerator) {
            $w[] = '(uintptr_t)g_';
        }
        if ($t === 'phpn_scope_this(sc)') {
            $w[] = '(uintptr_t)sc';
        }
        foreach ($this->liveTemps as $lt) {
            $w[] = $lt;
        }
        return implode(', ', array_unique($w));
    }

    /** the start of a statement (line l): its __destruct check */
    private function stmtMark(int $loc): string
    {
        if (!$this->programHasDestructor()) {
            return "PHPN_STMT($loc);";
        }
        $w = $this->liveWords();
        return "PHPN_STMT_L($loc" . ($w !== '' ? ", $w" : '') . ');';
    }

    /** a __destruct check inside a statement or at the end of a block (PHPN_DTOR_POINT()) */
    private function dtorPoint(string $extra = ''): string
    {
        $w = $this->liveWords();
        $w = $w !== '' && $extra !== '' ? "$w, $extra" : $w . $extra;
        return 'PHPN_LIVE_CHECK(' . $w . ');';
    }

    private function stmts(array $stmts): void
    {
        foreach ($stmts as $s) {
            $this->stmt($s);
        }
        $last = $stmts ? $stmts[count($stmts) - 1] : null;
        if (($last instanceof A\ExprStmt || $last instanceof A\Unset_) && $this->programHasDestructor()) {
            // what the last statement of a block dropped is destructed before the block ends (the end of a function
            // or of a fiber, a try block), as PHP frees a temporary at the end of its statement
            $this->emit($this->dtorPoint());
        }
    }

    private function body(array $stmts): void
    {
        $this->indent++;
        $this->stmts($stmts);
        $this->indent--;
    }

    /** @var array<int, bool> fileIdx => a library file of classes PHP has built in */
    private array $internalFiles = [];

    /**
     * The library files that stand in for classes and functions PHP implements in C (lib/fiber.php, lib/sodium.php,
     * lib/openssl.php): their statements do not set
     * the current line, so an error they raise names the caller's file and line, as an internal method's does.
     */
    private function isInternalFile(int $fileIdx): bool
    {
        return $this->internalFiles[$fileIdx] ??= preg_match('#/(lib/(fiber|sodium|openssl|spl|mbstring|reflection)|src/prelude)\.php$#', (string)($this->files[$fileIdx] ?? '')) === 1
            && str_starts_with((string)$this->files[$fileIdx], dirname(__DIR__, 2) . '/');
    }

    private function stmt(A\Stmt $s): void
    {
        $this->curLine = $s->line;
        if ($s->line && !($s instanceof A\Block || $s instanceof A\Nop || $s instanceof A\FunctionDecl
                || $s instanceof A\ClassDecl || $s instanceof A\InlineHtml || $s instanceof A\Global_)
            && !$this->isInternalFile($s->fileIdx)) {
            if ($this->lineDirectives) {
                $this->emitLineDirective($s);
            }
            $this->emit($this->stmtMark(self::loc($s->fileIdx, $s->line)));
        }
        switch (true) {
            case $s instanceof A\Echo_:
                foreach ($s->exprs as $e) {
                    if ($e instanceof A\StrLit) {
                        $this->emit($this->programHasDestructor() ? $this->dtorPoint() . ' phpn_write(' . $this->cStr($e->value) . ', ' . strlen($e->value) . ');'
                            : 'phpn_echo_lit(' . $this->cStr($e->value) . ', ' . strlen($e->value) . ');');
                    } elseif ($this->programHasDestructor()) {
                        // the destructors due run before the output (the value is evaluated first, as in PHP)
                        $t = $this->tmp();
                        $this->emit("{ Value $t = " . $this->expr($e) . '; ' . $this->dtorPoint("(uintptr_t)$t.p") . " phpn_echo($t); }");
                    } else {
                        $this->emit('phpn_echo_v(' . $this->expr($e) . ');');
                    }
                }
                return;
            case $s instanceof A\InlineHtml:
                $this->emit(($this->programHasDestructor() ? $this->dtorPoint() . ' ' : '') . 'phpn_echo_lit(' . $this->cStr($s->text) . ', ' . strlen($s->text) . ');');
                return;
            case $s instanceof A\ExprStmt:
                if (!$s->voidCast && ($w = $this->noDiscardMsg($s->expr)) !== null) {
                    $this->emit(is_array($w) ? $w[0] : 'phpn_user_nodiscard(' . $this->cStr($w) . ');');
                }
                $this->emit($this->exprStmt($s->expr) . ';');
                return;
            case $s instanceof A\Block:
                $this->stmts($s->stmts);
                return;
            case $s instanceof A\Try_:
                $this->genTry($s);
                return;
            case $s instanceof A\ClassDecl:    // collected up front; #[\Deprecated] traits warn where it is declared
                foreach ($s->traits as $t) {
                    $ti = $this->classes[strtolower(ltrim($t, '\\'))] ?? null;
                    if ($ti !== null && ($msg = $this->deprecatedMsg($ti->decl->attrs, "Trait {$ti->name()} used by {$s->name}")) !== null) {
                        $this->emit('phpn_line = ' . self::loc($s->fileIdx, $s->line) . '; phpn_error(16384, ' . $this->cStr($msg) . ');');
                    }
                }
                return;
            case $s instanceof A\Nop:
            case $s instanceof A\FunctionDecl: // collected up front
            case $s instanceof A\Global_:      // bound in the scope
                return;
            case $s instanceof A\If_:
                $this->genIf($s);
                return;
            case $s instanceof A\While_:
                $l = $this->pushLoop();
                $this->emit('while (' . $this->cond($s->cond) . ') {');
                $this->body($s->body);
                $this->emit("    {$l['cont']}:;");
                $this->emit('}');
                $this->popLoop($l);
                return;
            case $s instanceof A\DoWhile:
                $l = $this->pushLoop();
                $this->emit('do {');
                $this->body($s->body);
                $this->emit("    {$l['cont']}:;");
                $this->emit('} while (' . $this->cond($s->cond) . ');');
                $this->popLoop($l);
                return;
            case $s instanceof A\For_:
                $this->genFor($s);
                return;
            case $s instanceof A\Foreach_:
                $this->genForeach($s);
                return;
            case $s instanceof A\Switch_:
                $this->genSwitch($s);
                return;
            case $s instanceof A\Break_:
            case $s instanceof A\Continue_:
                $kind = $s instanceof A\Break_ ? 'break' : 'continue';
                $n = count($this->loops);
                if ($n === 0) {
                    $this->error("'$kind' not in the 'loop' or 'switch' context", $s);
                }
                if ($s->levels > $n) {
                    $this->error("Cannot '$kind' {$s->levels} level" . ($s->levels > 1 ? 's' : ''), $s);
                }
                $l = $this->loops[$n - $s->levels];
                $this->dropForeachIters($n - $s->levels + 1);
                $this->unwindTry($n - $s->levels);
                $this->emit('goto ' . ($kind === 'break' ? $l['brk'] : $l['cont']) . ';');
                return;
            case $s instanceof A\Return_:
                $this->genReturn($s);
                return;
            case $s instanceof A\Goto_:
                $this->genGoto($s);
                return;
            case $s instanceof A\Label:
                $this->genLabel($s);
                return;
            case $s instanceof A\Unset_:
                foreach ($s->targets as $t) {
                    if ($t instanceof A\Variable && ($this->scope->vars[$t->name]['rebind'] ?? false) && !isset($this->scope->kinds[$t->name])) {
                        // a reference variable: unset() breaks the link — the referenced value (another variable,
                        // a property, an array element) keeps its value and $x gets a fresh slot
                        $p = $this->var($t->name, 'ptr');
                        $h = $this->scope->vars[$t->name]['holder'] ?? null;
                        $this->emit($h !== null ? "phpn_ref_release(&$h); $p = phpn_box(); $h = $p;" : "$p = phpn_box();");
                    } elseif ($t instanceof A\Variable && isset($this->scope->owned[$t->name])) {
                        $this->emit($this->ownUnset($t->name));
                    } elseif ($t instanceof A\Variable) {
                        $this->emit('phpn_assign(' . $this->var($t->name, 'ptr') . ', PHPN_NULL);');
                    } elseif ($t instanceof A\Index && $t->key !== null && $t->base instanceof A\Variable && isset($this->scope->ownedArr[$t->base->name])) {
                        $this->emit($this->ownUnsetDim($t));
                    } elseif ($t instanceof A\Index && $t->key !== null) {
                        $b = $t->base;
                        if ($b instanceof A\Index && $b->key !== null && $this->pureLval($b)) {
                            // unset($a['x']['y']) must not create $a['x'] when it is missing
                            $this->emit('if (' . $this->issetCond(new A\Isset_([$b])) . ') phpn_unset_dim(' . $this->lvalPtr($b) . ', ' . $this->expr($t->key) . ');');
                            continue;
                        }
                        $this->emit('phpn_unset_dim(' . $this->lvalPtr($t->base) . ', ' . $this->expr($t->key) . ');');
                    } elseif ($t instanceof A\PropFetch && !$t->nullsafe) {
                        [$pre, $n, $len] = $this->propName($t->name);
                        $this->emit("{ {$pre}phpn_prop_unset(" . $this->expr($t->obj) . ", $n, $len, " . $this->scopeC() . '); }');
                    } elseif ($t instanceof A\StaticPropFetch && is_string($t->class) && is_string($t->name)) {
                        // an Error once the class is found (autoloaded)
                        $lc = strtolower(ltrim($t->class, '\\'));
                        $cls = in_array($lc, ['self', 'parent', 'static'], true) ? ($lc === 'static' ? $this->calledC($t) : '&' . $this->resolveClassName($t->class, $t)->cname)
                            : 'phpn_class_lookup(' . $this->cStr(ltrim($t->class, '\\')) . ', ' . strlen(ltrim($t->class, '\\')) . ', true)';
                        $this->emit('phpn_line = ' . self::loc($t->fileIdx, $t->line) . '; phpn_throwf(&cls_Error, "Attempt to unset static property %s::$%s", '
                            . "($cls)->name, " . $this->cStr($t->name) . ');');
                    } elseif ($t instanceof A\VarVar) {
                        $this->emit('phpn_assign(' . $this->varVarPtr($t, true) . ', PHPN_NULL);');
                    } else {
                        $this->error('Cannot unset this expression', $t);
                    }
                }
                return;
            case $s instanceof A\StaticVar:
                foreach ($s->vars as [$name, $init]) {
                    $lv = $this->var($name);
                    $c = $this->scope->vars[$name]['static'] ?? $lv;
                    try {
                        $val = $init !== null ? $this->constExpr($init) : 'PHPN_NULL';
                    } catch (CompileError) {
                        // PHP 8.3+: any expression, evaluated when the statement first runs
                        $this->emit("if (!{$c}_init) { Value st_ = " . $this->copyExpr($init) . "; {$c}_init = true; $lv = st_; }");
                        continue;
                    }
                    $this->emit("if (!{$c}_init) { {$c}_init = true; $lv = $val; }");
                }
                return;
            case $s instanceof A\ConstDecl:
                foreach ($s->consts as [$name, $e]) {
                    if (!$this->isLibFile($s->fileIdx)) {
                        $this->constExpr($e); // only the checks: a constant expression
                    }
                    if (($dep = self::constNameDeprecation($name)) !== null && !$this->isLibFile($s->fileIdx)) {
                        $this->emit('phpn_error(8192, ' . $this->cStr($dep) . ');');
                    }
                    $dup = $this->dupConsts[spl_object_id($s) . ':' . $name] ?? null;
                    if ($dup !== null) {
                        $warn = 'phpn_line = ' . self::loc($s->fileIdx, $s->line) . '; phpn_warn("Constant %s already defined, this will be an error in PHP 9", '
                            . $this->cStr($name) . ');';
                        $this->emit($dup === 'builtin' ? '(void)(' . $this->expr($e) . "); $warn"
                            : "{ Value cv = " . $this->copyExpr($e) . "; if ({$this->userConsts[$name]}.t != T_UNDEF) { $warn } else {$this->userConsts[$name]} = cv; }");
                        continue;
                    }
                    $this->emit($this->userConsts[$name] . ' = ' . $this->copyExpr($e) . ';');
                }
                return;
        }
        $this->error('Unsupported statement ' . get_class($s), $s);
    }

    /**
     * goto: a C goto. Leaving try blocks pops their handlers; a forward jump is patched when its label is reached
     * (the label's try depth is known only then). Jumping out of a try block that has finally is not supported.
     */
    private function genGoto(A\Goto_ $s): void
    {
        $lc = strtolower($s->label);
        if (isset($this->scope->labels[$lc])) {
            $this->emit(self::dropItersCode($this->loops, $this->scope->labelLoops[$lc]) . $this->gotoCode($lc, $this->scope->labels[$lc], $s));
            return;
        }
        $this->scope->pendingGotos[$lc][] = [count($this->out), $this->tryStack, $s, $this->loops];
        $this->emit('/* goto */');
    }

    /**
     * the iterators of the foreach-by-reference loops a goto leaves: those of $loops from index $from (PHP does not
     * allow a goto into a loop, so the loops around the label are the first ones of the loops around the goto)
     */
    private static function dropItersCode(array $loops, int $from): string
    {
        $code = '';
        for ($i = count($loops) - 1; $i >= $from; $i--) {
            if (isset($loops[$i]['feit'])) {
                $t = $loops[$i]['feit'];
                $code .= "if ($t.slot != UINT32_MAX) phpn_ht_iter_del(&$t); ";
            }
        }
        return $code;
    }

    private function genLabel(A\Label $s): void
    {
        $lc = strtolower($s->name);
        if (isset($this->scope->labels[$lc])) {
            $this->error("Label '{$s->name}' already defined", $s);
        }
        $depth = count($this->tryStack);
        $this->scope->labels[$lc] = $depth;
        $this->scope->labelLoops[$lc] = count($this->loops);
        foreach ($this->scope->pendingGotos[$lc] ?? [] as [$idx, $stack, $g, $loops]) {
            $saved = $this->tryStack;
            $this->tryStack = $stack;
            $this->out[$idx] = str_replace('/* goto */', self::dropItersCode($loops, count($this->loops)) . $this->gotoCode($lc, $depth, $g), $this->out[$idx]);
            $this->tryStack = $saved;
        }
        unset($this->scope->pendingGotos[$lc]);
        $this->emit('lbl_' . self::mangle($lc) . ': ;');
    }

    private function gotoCode(string $lc, int $depth, A\Node $node): string
    {
        $pops = '';
        for ($i = count($this->tryStack) - 1; $i >= $depth; $i--) {
            if ($this->tryStack[$i]['finally'] !== null) {
                $this->error("'goto' out of a try block with finally is not supported", $node);
            }
            $pops .= $this->tryStack[$i]['pop'] . ' ';
        }
        return "{ {$pops}goto lbl_" . self::mangle($lc) . '; }';
    }

    /**
     * Package code: Foo::bar(), new Foo, Foo::X naming a class that does not exist (an optional extension or package,
     * e.g. `class_exists(\Locale::class) ? \Locale::getDefault() : 'en'`) throws Error when evaluated instead of
     * making the whole method a stub; `$x instanceof Foo` is false.
     */
    private function unknownClassLenient(A\Expr $e, \Closure $gen, ?string $instead = null): string
    {
        if (!isset($this->lenientFiles[$e->fileIdx])) {
            return $gen();
        }
        $saved = [count($this->out), count($this->defs), count($this->protos)];
        try {
            return $gen();
        } catch (\Phpn\CompileError $err) {
            if (!preg_match('/^Class "[^"]+" not found$/', $err->getMessage())) {
                throw $err;
            }
            array_splice($this->out, $saved[0]);
            array_splice($this->defs, $saved[1]);
            array_splice($this->protos, $saved[2]);
            return $instead ?? '(phpn_throwf(&cls_Error, "%s", ' . $this->cStr($err->getMessage()) . '), PHPN_NULL)';
        }
    }

    /** Expression used as a statement: the result is not needed, so simpler code */
    private function exprStmt(A\Expr $e): string
    {
        if ($e instanceof A\IncDec && !$e->prefix) {
            $e = new A\IncDec($e->target, $e->inc, true);
        }
        if ($e instanceof A\New_ && is_string($e->class) && !self::hasNamedArgs($e->args) && $e->anonClass === null
            && (isset($this->classes[strtolower(ltrim($e->class, '\\'))]) || in_array(strtolower($e->class), ['self', 'parent'], true))
            && ($info = $this->resolveClassName($e->class, $e)) !== null && isset($info->methods['__destruct'])
            && !$info->isAbstract() && !$info->isInterface() && !($info->decl->flags & (A\ClassDecl::ENUM | A\ClassDecl::TRAIT))
            && (($ctor = $info->methods['__construct'] ?? null) === null || ClassInfo::canAccess($ctor['vis'], $ctor['decl'], $this->scope->cls))) {
            // `new X(...);`: made in a frame of its own (runtime/gc.c), so that no copy of it stays in this one; a
            // constructor that keeps no $this (OwnVars): destructed at once
            $line = 'phpn_line = ' . self::loc($e->fileIdx, $e->line) . ';';
            $fn = $this->ownEligibleNew($e) !== null ? 'phpn_new_release' : 'phpn_new_discard';
            if ($ctor === null) {
                return "({ $line $fn(&{$info->cname}, 0, NULL); })";
            }
            $a = $this->callArgs($e->args, [], self::paramRefPos($ctor['node']->params));
            if ($a['n'] !== null) {
                $this->checkMethodArgs($ctor, $a['n'], $e, $info->name() . '::__construct');
            }
            return "({ $line {$a['pre']}$fn(&{$info->cname}, {$a['argc']}, {$a['argv']}); })";
        }
        if ($e instanceof A\Call || $e instanceof A\MethodCall || $e instanceof A\StaticCall || $e instanceof A\CallValue) {
            // an object with __destruct that nothing else references is destructed now, as in PHP
            return 'phpn_discard(' . $this->expr($e) . ')';
        }
        return '(void)' . $this->expr($e);
    }

    private function genIf(A\If_ $s): void
    {
        $this->emit('if (' . $this->cond($s->cond) . ') {');
        $this->body($s->then);
        foreach ($s->elseifs as [$c, $b]) {
            $this->curLine = $c->line;
            $this->emit('} else if (' . $this->cond($c) . ') {');
            $this->body($b);
        }
        if ($s->else !== null) {
            $this->emit('} else {');
            $this->body($s->else);
        }
        $this->emit('}');
    }

    /** the iterators of the foreach loops by reference from loop $from in (a jump out of them: break, return) */
    private function dropForeachIters(int $from): void
    {
        if (($code = self::dropItersCode($this->loops, $from)) !== '') {
            $this->emit(rtrim($code));
        }
    }

    private function pushLoop(bool $isSwitch = false): array
    {
        $id = ++$this->labelN;
        $l = ['brk' => "brk_$id", 'cont' => $isSwitch ? "brk_$id" : "cont_$id"];
        $this->loops[] = $l;
        return $l;
    }

    private function popLoop(array $l): void
    {
        array_pop($this->loops);
        $this->emit("{$l['brk']}:;");
    }

    /** phpn_line for an expression evaluated apart from a statement (the condition and step of for) */
    private function emitExprLine(A\Expr $e): void
    {
        if ($e->line && !$this->isInternalFile($e->fileIdx)) {
            $this->emit($this->stmtMark(self::loc($e->fileIdx, $e->line)));
        }
    }

    private function genFor(A\For_ $s): void
    {
        $l = $this->pushLoop();
        $this->emit('{');
        $this->indent++;
        foreach ($s->init as $e) {
            $this->emit($this->exprStmt($e) . ';');
        }
        $this->emit('for (;;) {');
        $this->indent++;
        if ($s->cond) {
            $conds = $s->cond; // not the node's own array: a function body may be generated twice (NumGen)
            $this->emitExprLine($conds[0]);
            $last = array_pop($conds);
            foreach ($conds as $e) {
                $this->emit($this->exprStmt($e) . ';');
            }
            $this->emit('if (!(' . $this->cond($last) . ')) break;');
        }
        $this->indent--;
        $this->body($s->body);
        $this->emit("    {$l['cont']}:;");
        if ($s->step) {
            $this->indent++;
            $this->emitExprLine($s->step[0]); // the line of the step expressions, not of the body's last statement
            $this->indent--;
        }
        foreach ($s->step as $e) {
            $this->emit('    ' . $this->exprStmt($e) . ';');
        }
        $this->emit('}');
        $this->indent--;
        $this->emit('}');
        $this->popLoop($l);
    }

    private function genForeach(A\Foreach_ $s): void
    {
        // foreach ($a as [&$x, $y]): by reference too
        if ($s->byRef || ($s->valueVar instanceof A\ArrayLit && self::listHasRef($s->valueVar) && !isset($this->lenientFiles[$s->fileIdx]))) {
            $this->genForeachRef($s);
            return;
        }
        $n = ++$this->tmpN;
        [$it, $k, $v] = ["it$n", "fk$n", "fv$n"];
        $this->emit('{');
        $this->indent++;
        $this->emit("PIter $it; Value $k, $v;");
        $this->emit("phpn_iter_begin(&$it, " . $this->expr($s->subject) . ', ' . $this->scopeC() . ');');
        $l = $this->pushLoop();
        // each step runs on the foreach's line (a generator resumed or Iterator::next() called by it shows that line)
        $ln = $s->line && !$this->isInternalFile($s->fileIdx) ? 'phpn_line = ' . self::loc($s->fileIdx, $s->line) . ', ' : '';
        $this->emit("while (({$ln}phpn_iter_next(&$it, &$k, &$v))) {");
        $this->indent++;
        if ($s->keyVar !== null) {
            $this->emit($this->assignTo($s->keyVar, $k) . ';');
        }
        $this->emit($this->assignTo($s->valueVar, "phpn_copy($v)") . ';');
        $this->indent--;
        $saved = $this->liveTemps;
        $this->liveTemps[] = "(uintptr_t)$it.a";
        $this->liveTemps[] = "(uintptr_t)$it.obj.p";
        $this->body($s->body);
        $this->liveTemps = $saved;
        $this->emit("    {$l['cont']}:;");
        $this->emit('}');
        array_pop($this->loops);
        $this->emit("{$l['brk']}:;");
        $this->emit("phpn_iter_end(&$it);");
        if ($this->programHasDestructor() && !$s->subject instanceof A\Variable) {
            // the generator or Iterator the loop made (`foreach (gen() as ...)`) is dropped when it ends
            $this->emit("if ($it.kind >= 2) phpn_dtor_drop($it.obj, true);");
        }
        $this->indent--;
        $this->emit('}');
    }

    /** foreach ($arr as $k => &$v): by reference to the elements */
    private function genForeachRef(A\Foreach_ $s): void
    {
        // foreach ($a as &$obj->p) / &$arr[k]: each element is made a reference and bound to that target
        $simple = $s->valueVar instanceof A\Variable;
        $list = $s->valueVar instanceof A\ArrayLit;
        if (!$simple && !$list && !(($s->valueVar instanceof A\PropFetch || $s->valueVar instanceof A\StaticPropFetch || $s->valueVar instanceof A\Index)
            && !isset($this->lenientFiles[$s->fileIdx]))) {
            $this->error('foreach by reference supports only a simple variable as value', $s);
        }
        $n = ++$this->tmpN;
        $fs = "fr$n";
        $i = "fi$n";
        $vp = $simple ? $this->var($s->valueVar->name, 'ptr') : null;
        $vh = $simple ? ($this->scope->vars[$s->valueVar->name]['holder'] ?? null) : null;
        $bindTo = fn (string $ptr) => $simple ? "$vp = $ptr;"
            : ($list ? $this->destructureRef($s->valueVar, $ptr) : $this->bindRef($s->valueVar, $ptr, $s)) . ';';
        $this->emit('{');
        $this->indent++;
        // foreach (f() as &$v): the array f() returned by reference, or a temporary one
        $writable = self::isWritable($s->subject);
        $this->emit("Value *$fs = " . ($writable ? $this->lvalPtr($s->subject)
            : (self::isCallExpr($s->subject) ? $this->callRefPtr($s->subject, 0) : 'phpn_retref_box(' . $this->expr($s->subject) . ')')) . ';');
        if ($vh !== null) {
            $this->emit("phpn_ref_release(&$vh);");
        }
        // foreach ($obj as &$v): the properties visible here, each made a reference
        $this->emit("PObjRefIter {$i}o;");
        // over an array: an iterator registered with it (see PHtIter): the array's own operations move its position
        // (an empty array is not registered: the loop ends at once; an array that a loop over an object made is not
        // either: phpn_ht_iter_switch() ends the loop)
        $this->emit("PHtIter {$i}t; {$i}t.slot = UINT32_MAX; {$i}t.a = NULL; {$i}t.pos = 0;");
        $this->emit("if ({$fs}->t == T_ARRAY || ({$fs}->t == T_OBJECT && phpn_obj_ref_begin(*$fs, " . $this->scopeC() . ", &{$i}o))) {");
        $this->emit("    if ({$fs}->t == T_ARRAY) { if ({$fs}->a->used) { phpn_sep($fs); phpn_ht_iter_add(&{$i}t, {$fs}->a, "
            . ($simple ? "&$vp" : 'NULL') . "); } else {$i}t.a = {$fs}->a; }");
        $l = $this->pushLoop();
        $this->loops[count($this->loops) - 1]['feit'] = "{$i}t";
        $this->emit("    for (;;) {");
        $this->indent += 2;
        $this->emit("if ({$fs}->t == T_OBJECT) {");
        $this->emit("    Value {$i}k; Value *{$i}r = phpn_obj_ref_next(*$fs, &{$i}o, " . $this->scopeC() . ", &{$i}k);");
        $this->emit("    if (!{$i}r) break;");
        // (PHP binds the value before it assigns the key)
        $this->emit('    ' . $bindTo("{$i}r"));
        if ($s->keyVar !== null) {
            $this->emit('    ' . $this->assignTo($s->keyVar, "{$i}k") . ';');
        }
        $this->emit('} else {');
        $this->emit("    if ({$fs}->t != T_ARRAY) break;");
        $this->emit("    uint32_t $i = phpn_fe_rw_fetch($fs, &{$i}t);");
        $this->emit("    if ($i == UINT32_MAX) break;");
        // an element that is a reference: $v shares its box (an element of a temporary array: a box of its own)
        // (in a generator that yields by reference, each element becomes a reference: it may be yielded)
        $this->emit('    ' . $bindTo($simple ? ($this->scope->genByRef && $writable ? "phpn_dim_ref($fs, {$fs}->a->e[$i].key)"
                : "{$fs}->a->e[$i].val.t == T_REF ? {$fs}->a->e[$i].val.p : &{$fs}->a->e[$i].val")
            : ($list ? "phpn_dim_w($fs, {$fs}->a->e[$i].key)"
                : ($writable ? "phpn_dim_ref($fs, {$fs}->a->e[$i].key)" : "phpn_retref_box(phpn_copy(phpn_deref({$fs}->a->e[$i].val)))"))));
        if ($s->keyVar !== null) {
            $this->emit('    ' . $this->assignTo($s->keyVar, "{$fs}->a->e[$i].key") . ';');
        }
        $this->emit('}');
        $this->indent -= 2;
        $saved = $this->liveTemps;
        array_push($this->liveTemps, "(uintptr_t)$fs", "(uintptr_t){$i}o.it.a", "(uintptr_t){$i}o.it.obj.p");
        $this->body(array_merge($s->body, []));
        $this->liveTemps = $saved;
        $this->indent++;
        $this->emit("    {$l['cont']}:;");
        $this->emit('}');
        array_pop($this->loops);
        // (break lands here: the iterator goes, $v is settled)
        $this->emit("{$l['brk']}:;");
        $this->emit("if ({$i}t.slot != UINT32_MAX) phpn_ht_iter_del(&{$i}t);");
        if ($simple) {
            // after the loop $v stays a reference to the last element, as in PHP: an element it points into becomes a
            // reference (a box does not move when the array is reallocated); over the properties of an object, or what
            // a generator yielded by reference, it is a box already
            $this->emit("if ({$fs}->t == T_OBJECT && (!{$i}o.iter || {$i}o.it.kind == 3)) { " . ($vh !== null ? "phpn_ref_hold($vp); $vh = $vp; " : '') . '}');
            $this->emit("else if ({$fs}->t == T_ARRAY) { $vp = phpn_fe_rw_last($fs, $vp); " . ($vh !== null ? "$vh = $vp; " : '') . '}');
            $this->emit("else { Value *nb_ = phpn_box(); *nb_ = phpn_copy(*$vp); $vp = nb_; " . ($vh !== null ? "$vh = nb_; " : '') . '}');
        }
        $this->indent--;
        $this->emit('}');
        $this->indent--;
        $this->emit('}');
    }

    /** $a = &$b */
    private function assignRef(A\AssignRef $e): string
    {
        if ($e->target instanceof A\Index && isset($this->lenientFiles[$e->fileIdx])) {
            $this->error('Reference assignment is supported only to a simple variable', $e);
        }
        return $this->bindRef($e->target, $this->refSourcePtr($e->source, $e), $e);
    }

    /** target = &storage ($src: a C expression for the Value* of the storage); the value is the result */
    private function bindRef(A\Expr $target, string $src, A\Node $at): string
    {
        $t = $this->tmp();
        if ($target instanceof A\Index) {
            // $a[k] = &$x / $a[] = &$x: the element shares the storage of the source
            $base = $this->lvalPtr($target->base);
            if ($target->key === null) {
                return "({ Value *$t = $src; phpn_dim_bind($base, PHPN_NULL, false, $t); })";
            }
            $k = $this->tmp();
            return "({ Value *$t = $src; Value $k = " . $this->expr($target->key) . "; phpn_dim_bind($base, $k, true, $t); })";
        }
        if ($target instanceof A\PropFetch) {
            // $obj->p = &$x: the property slot holds a reference to the storage of the source
            if ($target->nullsafe) {
                $this->error("Can't use nullsafe operator in write context", $target);
            }
            $o = $this->tmp();
            [$pre, $n, $len] = $this->propName($target->name);
            return "({ Value *$t = $src; Value $o = " . $this->expr($target->obj) . "; {$pre}phpn_prop_bind($o, $n, $len, "
                . $this->scopeC() . ", $t, " . ($this->isStrict($at) ? 'true' : 'false') . '); })';
        }
        if ($target instanceof A\StaticPropFetch) {
            $sl = $this->tmp();
            return "({ Value *$t = $src; Value *$sl = " . $this->staticPropSlot($target) . "; phpn_slot_bind($sl, $t, "
                . $this->staticPropInfo($target) . ', ' . ($this->isStrict($at) ? 'true' : 'false') . "); *phpn_pslot($sl); })";
        }
        if (!($target instanceof A\Variable) || !($this->scope->vars[$target->name]['boxed'] ?? false)) {
            $this->error('Reference assignment is supported only to a simple variable', $at);
        }
        $tp = $this->var($target->name, 'ptr');
        $h = $this->scope->vars[$target->name]['holder'] ?? null;
        if ($h === null) {
            return "({ $tp = phpn_ref_hold($src); *$tp; })";
        }
        return "({ Value *$t = $src; phpn_ref_release(&$h); $tp = phpn_ref_hold($t); $h = $tp; *$tp; })";
    }

    /** the storage the source of `... = &source` names (Value*): a variable, a property, a static, an array element */
    private function refSourcePtr(A\Expr $src, A\Node $at): string
    {
        if ($src instanceof A\Variable && $src->name !== 'this') {
            // (a variable that a foreach by reference binds: its element becomes a reference, phpn_ref_src())
            return ($this->scope->vars[$src->name]['boxed'] ?? false) ? 'phpn_ref_src(' . $this->var($src->name, 'ptr') . ')'
                : $this->var($src->name, 'ptr');
        }
        if ($src instanceof A\Variable) {
            return 'phpn_retref_box(' . $this->var('this') . ')'; // &$this: a reference to a copy of the handle
        }
        if ($src instanceof A\PropFetch) {
            // the property becomes a reference (a box the object and the variable share)
            if ($src->nullsafe) {
                $this->error('Cannot take reference of a nullsafe chain', $src);
            }
            [$pre, $n, $len] = $this->propName($src->name);
            $cache = is_string($src->name) ? $this->newCache('PPropCache') : 'NULL';
            $o = $this->tmp();
            return "({ Value $o = " . $this->expr($src->obj) . "; {$pre}phpn_prop_ref($o, $n, $len, $cache, " . $this->scopeC() . '); })';
        }
        if ($src instanceof A\StaticPropFetch) {
            return 'phpn_slot_ref(' . $this->staticPropSlot($src) . ', ' . $this->staticPropInfo($src) . ')';
        }
        if ($src instanceof A\Index) {
            if (isset($this->lenientFiles[$at->fileIdx]) && $src->key !== null) {
                // package code: $x = &$arr['k'] points at the element (created when missing), as foreach by
                // reference does; it stays linked while the array is not reallocated
                return $this->lvalPtr($src);
            }
            // $x = &$a['k'] / &$a[] / &$a['x']['y'] / &$obj->list['k']: the element becomes a reference (a box
            // that the array and the variable share)
            $base = $this->lvalPtr($src->base);
            if ($src->key === null) {
                return "phpn_dim_append_ref($base)";
            }
            return "phpn_dim_ref($base, " . $this->expr($src->key) . ')';
        }
        if (self::isCallExpr($src)) {
            // $x = &f(): the storage f() returned by reference (function &f()), or its value in a new box
            return $this->callRefPtr($src, 1);
        }
        if ($src instanceof A\VarVar) {
            return $this->varVarPtr($src, true);
        }
        $this->error('Cannot assign by reference to a temporary expression (use a variable, property or array element)', $at);
    }

    /**
     * The storage a call returned by reference (see phpn_retref_take(), $notice is its argument). A call of a function
     * known to return by value is not looked up at run time (the arguments may have called one that returns by reference)
     */
    private function callRefPtr(A\Expr $call, int $notice): string
    {
        if ($call instanceof A\Call) {
            $lc = strtolower(ltrim($call->name, '\\'));
            if ($call->fallback !== null && !isset($this->functions[$lc])) {
                $lc = strtolower($call->fallback);
            }
            if (!isset($this->functions[$lc]) || !$this->functions[$lc]->byRefReturn) {
                $t = $this->tmp();
                $ln = $notice !== 0 && $call->line && !$this->isInternalFile($call->fileIdx) ? 'phpn_line = ' . self::loc($call->fileIdx, $call->line) . '; ' : '';
                return "({ Value $t = " . $this->expr($call) . '; ' . $ln . ($notice === 1 ? 'phpn_error(8, "Only variables should be assigned by reference"); '
                    : ($notice === 2 ? 'phpn_error(8, "Only variable references should be returned by reference"); '
                    : ($notice === 3 ? 'phpn_error(8, "Attempting to set reference to non referenceable value"); ' : ''))) . "phpn_retref_box($t); })";
            }
        }
        if ($notice !== 0 && $call->line && !$this->isInternalFile($call->fileIdx)) {
            $t = $this->tmp();
            return "({ Value $t = " . $this->expr($call) . '; phpn_line = ' . self::loc($call->fileIdx, $call->line) . "; phpn_retref_take($t, $notice); })";
        }
        return 'phpn_retref_take(' . $this->expr($call) . ", $notice)";
    }

    private static function isCallExpr(A\Expr $e): bool
    {
        return $e instanceof A\Call || $e instanceof A\CallValue || $e instanceof A\MethodCall || $e instanceof A\StaticCall;
    }

    /** function &f(): marks its returns (not those of the functions and classes it declares) */
    private static function markRefReturns(mixed $node): void
    {
        if (is_array($node)) {
            foreach ($node as $n) {
                self::markRefReturns($n);
            }
            return;
        }
        if (!$node instanceof A\Node || $node instanceof A\FunctionDecl || $node instanceof A\ClassDecl || $node instanceof A\Closure) {
            return;
        }
        if ($node instanceof A\Return_) {
            $node->byRef = true;
        }
        foreach (get_object_vars($node) as $k => $v) {
            if ($k !== 'line' && (is_array($v) || $v instanceof A\Node)) {
                self::markRefReturns($v);
            }
        }
    }

    /**
     * The storage `return <expr>;` of a function that returns by reference names, when it outlives the call (a
     * property, a static, a global, an array element, a variable used by reference); null for a plain local variable
     * (it goes away with the call: a copy in a new box is the same) and for other expressions
     */
    private function returnRefPtr(A\Expr $e, A\Node $at): ?string
    {
        if ($e instanceof A\Variable) {
            if ($e->name === 'this') {
                return null;
            }
            $v = $this->scope->vars[$e->name] ?? null;
            if ($v === null || !(($v['boxed'] ?? false) || str_starts_with($v['ptr'], '&g_') || str_starts_with($v['ptr'], '&s_'))) {
                return null;
            }
            return $this->var($e->name, 'ptr');
        }
        if (($e instanceof A\PropFetch && !$e->nullsafe) || $e instanceof A\StaticPropFetch || $e instanceof A\Index) {
            return $this->refSourcePtr($e, $at);
        }
        return null;
    }

    /** strlen(...), $obj->m(...), Foo::m(...), $f(...) */
    private function firstClassCallable(A\FirstClassCallable $f): string
    {
        $c = $f->call;
        if ($c instanceof A\Call) {
            $name = ltrim($c->name, '\\');
            $lc = strtolower($name);
            if ($c->fallback !== null && !isset($this->functions[$lc])) {
                $name = $c->fallback;
                $lc = strtolower($name);
            }
            if (isset($this->functions[$lc])) {
                return 'phpn_closure_new(fw_' . self::mangle($lc) . ', ' . $this->cStr($name) . ', 0, NULL)';
            }
            $bn = Builtins::resolve($lc);
            if ($this->builtinMeta($bn) !== null) {
                $this->byNameWrapped[$bn] = true;
                $this->protos[] = "static Value fa_$bn(PClosure *, int, Value *);";
                $this->fccBuiltins[$bn] = true;
                return "phpn_closure_new(fa_$bn, " . $this->cStr($bn) . ', 0, NULL)';
            }
            if (isset(Builtins::REF_FUNCS[$bn])) {
                return "phpn_closure_new(fwr_$bn, " . $this->cStr($bn) . ', 0, NULL)';
            }
            return $this->undefinedFunction($name, $c);
        }
        if ($c instanceof A\MethodCall) {
            $t = $this->tmp();
            [$pre, $n, $len] = $this->propName($c->name);
            return "({ Value $t = phpn_arr(2); phpn_lit_push(&$t, " . $this->expr($c->obj) . "); {$pre}phpn_lit_push(&$t, phpn_str($n, $len)); "
                . "phpn_closure_from_callable($t); })";
        }
        if ($c instanceof A\StaticCall) {
            if (is_string($c->class)) {
                $info = $this->resolveClassName($c->class, $c);
                $cls = $info ? $this->strConst($info->name()) : 'phpn_class_name(' . $this->calledC($c) . ')';
            } else {
                $cls = 'phpn_class_name(phpn_class_of_value(' . $this->expr($c->class) . '))';
            }
            return 'phpn_closure_from_callable(phpn_concat_n(3, (Value[]){' . $cls . ', ' . $this->strConst('::') . ', ' . $this->strConst($c->name) . '}))';
        }
        if ($c instanceof A\CallValue) {
            return 'phpn_closure_from_callable(' . $this->expr($c->callee) . ')';
        }
        $this->error('Unsupported first-class callable', $f);
    }

    private function genSwitch(A\Switch_ $s): void
    {
        $n = ++$this->tmpN;
        $sv = "sw_s$n";
        $cv = "sw_c$n";
        $this->emit('{');
        $this->indent++;
        $this->emit("Value $sv = " . $this->expr($s->subject) . ';');
        $default = -1;
        $chain = [];
        foreach ($s->cases as $i => $case) {
            if ($case->cond === null) {
                if ($default !== -1) {
                    $this->error('Switch statements may only contain one default clause', $case);
                }
                $default = $i;
                continue;
            }
            $chain[] = 'if (phpn_loose_eq(' . $sv . ', ' . $this->expr($case->cond) . ")) $cv = $i;";
        }
        $this->emit("int $cv = $default;");
        if ($chain) {
            $this->emit(implode(' else ', $chain));
        }
        $l = $this->pushLoop(true);
        $this->emit("switch ($cv) {");
        $saved = $this->liveTemps;
        $this->liveTemps[] = "(uintptr_t)$sv.p";
        foreach ($s->cases as $i => $case) {
            $this->emit("case $i:;");
            $this->body($case->body);
        }
        $this->liveTemps = $saved;
        $this->emit('}');
        $this->indent--;
        $this->emit('}');
        $this->popLoop($l);
    }

    /** @var array<array{ret: string, end: string, try: int}> */
    private array $includeStack = [];

    private function includeBlock(A\IncludeBlock $b): string
    {
        if ($b->guardOnly) {
            return 'phpn_bool(true)';
        }
        $n = ++$this->tmpN;
        $r = "ir$n";
        $end = "ie$n";
        $saved = [$this->out, $this->indent, $this->loops];
        $this->out = [];
        $this->indent = 2;
        $this->loops = [];
        $this->includeStack[] = ['ret' => $r, 'end' => $end, 'try' => count($this->tryStack)];
        if (!$b->isEval && $b->path !== '') {
            $this->emit('phpn_note_include(' . $this->cStr($b->path) . ');'); // for get_included_files()
        }
        $this->stmts($b->stmts);
        array_pop($this->includeStack);
        $body = implode("\n", $this->out);
        [$this->out, $this->indent, $this->loops] = $saved;
        if ($b->onceId !== null) {
            $flag = "inc_once_{$b->onceId}";
            $this->staticDecls[$flag] = "static bool $flag;";
            $body = $b->setsOnceOnly ? "    $flag = true;\n$body" : "    if ($flag) $r = phpn_bool(true); else { $flag = true;\n$body\n    }";
        }
        // the location is the include's again afterwards (a call in the same statement, `(require 'f.php')($x)`, is
        // reported at the including line in stack traces)
        return "({ int il$n = phpn_line; Value $r = " . ($b->isEval ? 'PHPN_NULL' : 'phpn_int(1)') . ";\n$body\n    $end:; phpn_line = il$n; $r; })";
    }

    private function genReturn(A\Return_ $s): void
    {
        $this->dropForeachIters(0);
        if ($this->includeStack) {
            $inc = end($this->includeStack);
            $val = $s->expr !== null ? $this->copyExpr($s->expr) : 'PHPN_NULL';
            $this->emit("{$inc['ret']} = $val;");
            $stack = $this->tryStack;
            for ($i = count($stack) - 1; $i >= $inc['try']; $i--) {
                $this->emit($stack[$i]['pop']);
                if ($stack[$i]['finally'] !== null) {
                    $this->tryStack = array_slice($stack, 0, $i);
                    $this->stmts($stack[$i]['finally']);
                }
            }
            $this->tryStack = $stack;
            $this->emit("goto {$inc['end']};");
            return;
        }
        if ($this->scope->kind === 'main') {
            if ($s->expr !== null) {
                $this->emit('(void)' . $this->expr($s->expr) . ';');
            }
            $this->unwindTry();
            $this->emit('return;');
            return;
        }
        $e = $s->expr;
        if ($e === null && $this->scope->retType !== null && !$this->scope->isGenerator) {
            $this->error('A function with return type must return a value' . ($this->scope->retNullable
                ? ' (did you mean "return null;" instead of "return;"?)' : ''), $s);
        }
        if ($s->byRef && $e !== null && !$this->scope->isGenerator) {
            $this->genRefReturn($s, $e);
            return;
        }
        if ($e === null) {
            $val = 'PHPN_NULL';
        } elseif ($e instanceof A\Variable && ($this->scope->vars[$e->name]['local'] ?? false)) {
            // Returning a local variable — ownership is transferred, no copy needed
            $val = $this->expr($e);
        } else {
            $val = $this->copyExpr($e);
        }
        $val = $this->checkReturn($val, $e);
        $own = $this->ownReturnCode();
        if ($this->tryStack) {
            $t = $this->tmp();
            $this->emit("{ Value $t = $val;");
            $saved = $this->liveTemps;
            $this->liveTemps[] = "(uintptr_t)$t.p";
            $this->unwindTry();
            $this->liveTemps = $saved;
            $this->emit("{$own}return $t; }");
            return;
        }
        if ($own !== '') {
            $t = $this->tmp();
            $this->emit("{ Value $t = $val; {$own}return $t; }");
            return;
        }
        $this->emit("return $val;");
    }

    /** the end of a function's body: its owning variables are released (OwnVars) */
    private function emitOwnReturn(): void
    {
        if (($own = $this->ownReturnCode()) !== '') {
            $this->emit($own);
        }
    }

    /** return <expr>; in a function that returns by reference: the value, and the storage (see phpn_retref) */
    private function genRefReturn(A\Return_ $s, A\Expr $e): void
    {
        $p = $this->tmp();
        $t = $this->tmp();
        $this->emit('{');
        if (($ptr = $this->returnRefPtr($e, $s)) !== null) {
            $this->emit("Value *$p = $ptr;");
            $this->emit("Value $t = " . $this->checkReturn("phpn_copy(*$p)", $e) . ';');
        } elseif (self::isCallExpr($e)) {
            // return f(): what f() returned by reference
            $this->emit("Value *$p = " . $this->callRefPtr($e, 2) . ';');
            $this->emit("Value $t = " . $this->checkReturn("phpn_copy(*$p)", $e) . ';');
        } else {
            if (!($e instanceof A\Variable)) {
                $this->emit('phpn_error(8, "Only variable references should be returned by reference");');
            }
            $this->emit("Value $t = " . $this->checkReturn($this->copyExpr($e), $e) . ';');
            $this->emit("Value *$p = phpn_retref_box($t);");
        }
        $this->unwindTry();
        $this->emit("return phpn_retref_ret($p, $t); }");
    }

    /* ======================= expressions ======================= */

    /** compile errors that PHP raises only when the code runs (lateErrors: thrown at that point) => exception class */
    private const LATE_ERRORS = [
        '/^Undefined constant /' => 'Error',
        '/^Unknown named parameter /' => 'Error',
        '/^Named parameter \\$\\w+ overwrites previous argument$/' => 'Error',
        '/^Internal function \\w+\\(\\) does not accept named variadic arguments$/' => 'ArgumentCountError',
        '/^(Class|Interface|Trait|Enum) ".*" not found$/' => 'Error',
        '/^Call to undefined (function|method) /' => 'Error',
        '/^Too few arguments to function /' => 'ArgumentCountError',
        '/^[\\w:]+\\(\\) expects (exactly|at least|at most) /' => 'ArgumentCountError',
        '/^Cannot instantiate (interface|enum|trait|abstract class) /' => 'Error',
        '/^Non-static method .* cannot be called statically$/' => 'Error',
        '/^Access to undeclared static property /' => 'Error',
        '/^Cannot access (private|protected) /' => 'Error',
        '/^Call to (private|protected) method /' => 'Error',
        '/^Cannot call abstract method /' => 'Error',
    ];

    private function expr(A\Expr $e): string
    {
        if (!$this->lateErrors) {
            return $this->exprCode($e);
        }
        $n = count($this->out);
        try {
            return $this->exprCode($e);
        } catch (\Phpn\CompileError $ce) {
            foreach (self::LATE_ERRORS as $re => $cls) {
                if (preg_match($re, $ce->getMessage())) {
                    array_splice($this->out, $n);
                    $line = $e->line ? 'phpn_line = ' . self::loc($e->fileIdx, $e->line) . ', ' : '';
                    return "($line phpn_throwf(&cls_$cls, \"%s\", " . $this->cStr($ce->getMessage()) . '), phpn_null())';
                }
            }
            throw $ce;
        }
    }

    private function exprCode(A\Expr $e): string
    {
        if ($e->line) {
            $this->curLine = $e->line;
        }
        if ($this->scope->ti !== null && ($t = $this->typedExpr($e)) !== null) {
            return $t;
        }
        if (($e instanceof A\New_ || $e instanceof A\StaticCall || $e instanceof A\ClassConstFetch || $e instanceof A\StaticPropFetch
                || $e instanceof A\Instanceof_) && is_string($e->class) && ($this->lateNames || $this->lateClasses)) {
            $e = $this->interpClassRef($e);
        }
        if (($e instanceof A\New_ || $e instanceof A\StaticCall || $e instanceof A\ClassConstFetch || $e instanceof A\StaticPropFetch)
            && is_string($e->class) && $this->scope->cls === null && !$this->scope->dynScope && $this->scope->scopeExprC === null
            && in_array($kw = strtolower($e->class), ['self', 'parent', 'static'], true)
            && ($this->scope->kind === 'main' || ($this->scope->kind === 'func' && in_array($this->scope->fnName, ['include', 'eval'], true)))) {
            // top-level code runs in the scope of whoever includes it: an Error when it runs without a class scope
            $msg = $e instanceof A\ClassConstFetch && strtolower($e->name) === 'class' ? "Cannot use \"$kw\" in the global scope"
                : "Cannot access \"$kw\" when no class scope is active";
            $line = $e->line ? 'phpn_line = ' . self::loc($e->fileIdx, $e->line) . ', ' : '';
            return "($line phpn_throwf(&cls_Error, \"%s\", " . $this->cStr($msg) . '), phpn_null())';
        }
        switch (true) {
            case $e instanceof A\IntLit:
                return $e->value === PHP_INT_MIN ? 'phpn_int(INT64_MIN)' : "phpn_int({$e->value}LL)";
            case $e instanceof A\FloatLit:
                return 'phpn_float(' . $this->floatLit($e->value) . ')';
            case $e instanceof A\StrLit:
                return $this->strConst($e->value);
            case $e instanceof A\BoolLit:
                return $e->value ? 'phpn_bool(true)' : 'phpn_bool(false)';
            case $e instanceof A\NullLit:
                return 'PHPN_NULL';
            case $e instanceof A\Interp:
                return $this->concat($e->parts);
            case $e instanceof A\BuiltinArg && str_ends_with($e->type, 'callable'):
                return 'phpn_bcb(' . $this->expr($e->value) . ', ' . ($e->type[0] === '?' ? 'true' : 'false')
                    . ', ' . $this->cStr($e->fn) . ", {$e->pos}, " . $this->cStr($e->param) . ')';
            case $e instanceof A\BuiltinArg:
                return 'phpn_barg(' . $this->expr($e->value) . ', ' . $this->typeC($e->type) . ', ' . ($this->isStrict($e) ? 'true' : 'false')
                    . ', ' . $this->cStr($e->fn) . ", {$e->pos}, " . $this->cStr($e->param) . ')';
            case $e instanceof A\Variable:
                if (isset($this->scope->undef[$e->name])) {
                    return 'phpn_undef_var(' . $this->cStr($e->name) . ')';
                }
                return $this->var($e->name);
            case $e instanceof A\VarVar:
                return '(*' . $this->varVarPtr($e, false) . ')';
            case $e instanceof A\Index:
                if ($e->key === null) {
                    $this->error('Cannot use [] for reading', $e);
                }
                if (($kc = $this->keyConst($e->key)) !== null) {
                    return "phpn_dim_get_k({$this->expr($e->base)}, $kc)";
                }
                [$pre, $c] = $this->ordered([$e->base, $e->key], [$this->expr($e->base), $this->expr($e->key)]);
                return self::wrap($pre, "phpn_dim_get({$c[0]}, {$c[1]})");
            case $e instanceof A\ArrayLit:
                if ($e->methodName) {
                    $t = $this->tmp();
                    return "({ Value $t = phpn_arr(2); phpn_arr_push($t.a, " . $this->copyExpr($e->items[0]->value) . "); phpn_arr_push($t.a, phpn_method_name("
                        . $this->copyExpr($e->items[1]->value) . ")); $t; })";
                }
                return $this->arrayLit($e);
            case $e instanceof A\Assign:
                return $this->assign($e);
            case $e instanceof A\Binary:
                return $this->binary($e);
            case $e instanceof A\Unary:
                return match ($e->op) {
                    '!' => 'phpn_bool(!' . $this->condParen($e->expr) . ')',
                    '-' => 'phpn_neg(' . $this->expr($e->expr) . ')',
                    '+' => 'phpn_plus(' . $this->expr($e->expr) . ')',
                    '~' => 'phpn_bnot(' . $this->expr($e->expr) . ')',
                };
            case $e instanceof A\Cast:
                return 'phpn_cast(' . $this->expr($e->expr) . ', ' . self::CAST_TYPES[$e->type] . ')';
            case $e instanceof A\IncDec:
                return $this->incDec($e);
            case $e instanceof A\Ternary:
                if ($e->then === null) {
                    $t = $this->tmp();
                    return "({ Value $t = " . $this->expr($e->cond) . "; phpn_truthy($t) ? $t : " . $this->expr($e->else) . '; })';
                }
                return '(' . $this->cond($e->cond) . ' ? ' . $this->expr($e->then) . ' : ' . $this->expr($e->else) . ')';
            case $e instanceof A\Call:
                return $this->call($e);
            case $e instanceof A\CallValue:
                if ($e->pfa !== null && ($msg = $this->pfaArgError($e->pfa)) !== null) {
                    return '({ phpn_throwf(&cls_ArgumentCountError, "%s", ' . $this->cStr($msg) . '); PHPN_NULL; })';
                }
                return $this->callValue($e);
            case $e instanceof A\ConstFetch:
                return $this->constFetch($e);
            case $e instanceof A\Isset_:
                return 'phpn_bool(' . $this->issetCond($e) . ')';
            case $e instanceof A\Empty_:
                return 'phpn_bool(!phpn_truthy(' . $this->quiet($e->expr) . '))';
            case $e instanceof A\Exit_:
                return '({ phpn_exit(' . ($e->expr ? $this->expr($e->expr) : 'PHPN_NULL') . '); PHPN_NULL; })';
            case $e instanceof A\Print_:
                return '({ phpn_echo(' . $this->expr($e->expr) . '); phpn_int(1); })';
            case $e instanceof A\Closure:
                if ($e->pfa !== null && ($msg = $this->pfaArgError($e->pfa)) !== null) {
                    return '({ phpn_throwf(&cls_ArgumentCountError, "%s", ' . $this->cStr($msg) . '); PHPN_NULL; })';
                }
                return $this->closure($e);
            case $e instanceof A\Match_:
                return $this->match($e);
            case $e instanceof A\New_:
                return $this->unknownClassLenient($e, fn () => $this->newExpr($e));
            case $e instanceof A\PropFetch:
                return $this->propFetch($e);
            case $e instanceof A\MethodCall:
                return $this->methodCall($e);
            case $e instanceof A\StaticCall:
                return $this->unknownClassLenient($e, fn () => $this->staticCall($e));
            case $e instanceof A\StaticPropFetch:
                return $this->unknownClassLenient($e, fn () => '(*' . $this->staticPropPtr($e) . ')');
            case $e instanceof A\ClassConstFetch:
                return $this->unknownClassLenient($e, fn () => $this->classConstFetch($e));
            case $e instanceof A\DynClassConstFetch:
                return $this->dynClassConstFetch($e);
            case $e instanceof A\Instanceof_:
                return $this->unknownClassLenient($e, fn () => 'phpn_bool(' . $this->instanceofCond($e) . ')', 'phpn_bool(false)');
            case $e instanceof A\Clone_:
                if ($e->with !== null) {
                    return 'phpn_clone_with(' . $this->expr($e->expr) . ', ' . $this->expr($e->with) . ', ' . $this->scopeC() . ')';
                }
                return 'phpn_clone(' . $this->expr($e->expr) . ')';
            case $e instanceof A\Silence:
                $sv = $this->tmp();
                $rv = $this->tmp();
                // (error_reporting() set inside the silenced code ends the silence for good, as in PHP: phpn_silence_epoch)
                return "({ int $sv = phpn_silence++, {$sv}e = phpn_silence_epoch; Value $rv = " . $this->expr($e->expr)
                    . "; phpn_silence = {$sv}e == phpn_silence_epoch ? $sv : 0; $rv; })";
            case $e instanceof A\Throw_:
                return '({ phpn_throw(' . $this->expr($e->expr) . '); PHPN_NULL; })';
            case $e instanceof A\MagicConst:
                return $e->name === '__namespace__' ? $this->strConst($e->resolved ?? '') : $this->magicConst($e);
            case $e instanceof A\IncludeBlock:
                return $this->includeBlock($e);
            case $e instanceof A\Yield_:
            case $e instanceof A\YieldFrom:
                return $this->yieldExpr($e);
            case $e instanceof A\AssignRef:
                return $this->assignRef($e);
            case $e instanceof A\FirstClassCallable:
                return $this->firstClassCallable($e);
            case $e instanceof A\DefaultArg:
                return '((Value){.t = T_UNDEF})';
            case $e instanceof A\DynInclude:
                $kind = ['include' => 0, 'include_once' => 1, 'require' => 2, 'require_once' => 3][$e->kind] ?? 0;
                $t = $this->tmp();
                return "({ int {$t}l = phpn_line; Value $t = phpn_include_dyn(" . $this->expr($e->path) . ", $kind, " . $this->cStr($this->files[$e->fileIdx] ?? $this->file)
                    . ', ' . $this->scopeDesc() . "); phpn_line = {$t}l; $t; })";
            case $e instanceof A\DynEval:
                $t = $this->tmp();
                return "({ int {$t}l = phpn_line; Value $t = phpn_eval_dyn(" . $this->expr($e->code) . ', ' . $this->scopeDesc() . "); phpn_line = {$t}l; $t; })";
            case $e instanceof A\Include_:
                $this->error('include/require could not be resolved at compile time', $e);
        }
        $this->error('Unsupported expression ' . get_class($e), $e);
    }

    private function floatLit(float $v): string
    {
        if (is_nan($v)) {
            return 'NAN';
        }
        if (is_infinite($v)) {
            return $v > 0 ? 'INFINITY' : '(-INFINITY)';
        }
        $s = var_export($v, true);
        return str_contains($s, '.') || str_contains($s, 'E') || str_contains($s, 'e') ? $s : "$s.0";
    }

    /** C boolean (bool) expression: for if/while and comparisons */
    private function cond(A\Expr $e): string
    {
        if ($this->scope->ti !== null && ($t = $this->typedCond($e)) !== null) {
            return $t;
        }
        if ($e instanceof A\BoolLit) {
            return $e->value ? 'true' : 'false';
        }
        if ($e instanceof A\Unary && $e->op === '!') {
            return '!' . $this->condParen($e->expr);
        }
        if ($e instanceof A\Isset_) {
            return $this->issetCond($e);
        }
        if ($e instanceof A\Instanceof_) {
            return $this->instanceofCond($e);
        }
        if ($e instanceof A\Binary && in_array($e->op, self::COND_OPS, true)) {
            $op = $e->op;
            if (in_array($op, ['&&', 'and'], true)) {
                return '(' . $this->cond($e->left) . ' && ' . $this->cond($e->right) . ')';
            }
            if (in_array($op, ['||', 'or'], true)) {
                return '(' . $this->cond($e->left) . ' || ' . $this->cond($e->right) . ')';
            }
            if ($op === 'xor') {
                return '(' . $this->cond($e->left) . ' != ' . $this->cond($e->right) . ')';
            }
            [$pre, [$l, $r]] = $this->ordered([$e->left, $e->right], [$this->expr($e->left), $this->expr($e->right)]);
            $c = match ($op) {
                '==' => "phpn_loose_eq($l, $r)",
                '!=', '<>' => "!phpn_loose_eq($l, $r)",
                '===' => "phpn_strict_eq($l, $r)",
                '!==' => "!phpn_strict_eq($l, $r)",
                '<' => "(phpn_cmp($l, $r) < 0)",
                '<=' => "(phpn_cmp($l, $r) <= 0)",
                '>' => "(phpn_cmp($r, $l) < 0)",
                '>=' => "(phpn_cmp($r, $l) <= 0)",
            };
            return self::wrap($pre, $c);
        }
        return 'phpn_truthy(' . $this->expr($e) . ')';
    }

    private function condParen(A\Expr $e): string
    {
        $c = $this->cond($e);
        return str_starts_with($c, '(') || str_starts_with($c, 'phpn_') ? $c : "($c)";
    }

    private function binary(A\Binary $e): string
    {
        $op = $e->op;
        if (in_array($op, self::COND_OPS, true)) {
            return 'phpn_bool(' . $this->cond($e) . ')';
        }
        if ($op === '.') {
            return $this->concat($this->flattenConcat($e));
        }
        if ($op === '??') {
            $t = $this->tmp();
            return "({ Value $t = " . $this->quiet($e->left) . "; $t.t != T_NULL ? $t : " . $this->expr($e->right) . '; })';
        }
        [$pre, [$l, $r]] = $this->ordered([$e->left, $e->right], [$this->expr($e->left), $this->expr($e->right)]);
        if ($op === '<=>') {
            return self::wrap($pre, "phpn_int(phpn_cmp($l, $r))");
        }
        $fn = self::ARITH[$op] ?? $this->error("Unsupported operator $op", $e);
        return self::wrap($pre, "$fn($l, $r)");
    }

    /** @return A\Expr[] */
    private function flattenConcat(A\Expr $e): array
    {
        if ($e instanceof A\Binary && $e->op === '.') {
            return array_merge($this->flattenConcat($e->left), $this->flattenConcat($e->right));
        }
        if ($e instanceof A\Interp) {
            return $e->parts;
        }
        return [$e];
    }

    /**
     * $var .= a . b . c: the parts are appended to $var directly (phpn_concat_assign_n), without first building
     * the right-hand side as a temporary string. Null if the right-hand side is not a concatenation.
     */
    private function concatAssign(string $ptr, A\Expr $value): ?string
    {
        if (!($value instanceof A\Interp) && !($value instanceof A\Binary && $value->op === '.')) {
            return null;
        }
        $merged = $this->mergeConcatParts($this->flattenConcat($value));
        if (count($merged) < 2) {
            return null;
        }
        $c = array_map(fn ($p) => $this->expr($p), $merged);
        [$pre, $c] = $this->ordered($merged, $c);
        return self::wrap($pre, "phpn_concat_assign_n($ptr, " . count($c) . ', ' . $this->valueArray($c) . ')');
    }

    /**
     * @param A\Expr[] $parts
     * @return A\Expr[]
     */
    private function mergeConcatParts(array $parts): array
    {
        // merge adjacent literals
        $merged = [];
        foreach ($parts as $p) {
            $last = end($merged);
            if ($p instanceof A\StrLit && $last instanceof A\StrLit) {
                $merged[key($merged)] = new A\StrLit($last->value . $p->value);
            } elseif (!($p instanceof A\StrLit && $p->value === '')) {
                $merged[] = $p;
            }
        }
        return array_values($merged);
    }

    /** @param A\Expr[] $parts */
    private function concat(array $parts): string
    {
        $merged = $this->mergeConcatParts($parts);
        if ($merged === []) {
            return $this->strConst('');
        }
        if (count($merged) === 1) {
            return 'phpn_to_str(' . $this->expr($merged[0]) . ')';
        }
        $c = array_map(fn ($p) => $this->expr($p), $merged);
        [$pre, $c] = $this->ordered($merged, $c);
        if (count($c) === 2) {
            return self::wrap($pre, "phpn_concat({$c[0]}, {$c[1]})");
        }
        return self::wrap($pre, 'phpn_concat_n(' . count($c) . ', ' . $this->valueArray($c) . ')');
    }

    /** Read without warnings (for isset, ??, empty) */
    private function quiet(A\Expr $e): string
    {
        if ($e instanceof A\Index && $e->key !== null) {
            if (($kc = $this->keyConst($e->key)) !== null) {
                return 'phpn_dim_get_quiet_k(' . $this->quiet($e->base) . ", $kc)";
            }
            return 'phpn_dim_get_quiet(' . $this->quiet($e->base) . ', ' . $this->expr($e->key) . ')';
        }
        if ($e instanceof A\PropFetch) {
            return $this->propFetch($e, true);
        }
        if ($e instanceof A\VarVar) { // (no warning for a variable that does not exist)
            return 'phpn_deref(*' . $this->varVarPtr($e, true) . ')';
        }
        if ($e instanceof A\StaticPropFetch) { // an uninitialized typed static property reads as null
            $sp = $this->tmp();
            $n = count($this->out);
            try {
                return $this->unknownClassLenient($e, fn () => "({ Value *$sp = " . $this->staticPropPtr($e, 0, true)
                    . "; {$sp}->t == T_UNDEF ? PHPN_NULL : *$sp; })");
            } catch (\Phpn\CompileError $ce) {
                // isset() / ?? / empty() of a static property the scope cannot see (or that is not declared): null
                if (!preg_match('/^(Cannot access (private|protected) property |Access to undeclared static property )/', $ce->getMessage())) {
                    throw $ce;
                }
                array_splice($this->out, $n);
                return 'PHPN_NULL';
            }
        }
        return $this->expr($e);
    }

    /** An lvalue whose evaluation has no side effects, so evaluating it twice is safe */
    private function pureLval(A\Expr $e): bool
    {
        return match (true) {
            $e instanceof A\Variable, $e instanceof A\StrLit, $e instanceof A\IntLit,
            $e instanceof A\ConstFetch, $e instanceof A\ClassConstFetch => true,
            $e instanceof A\Index => $e->key !== null && $this->pureLval($e->base) && $this->pureLval($e->key),
            $e instanceof A\PropFetch => !$e->nullsafe && is_string($e->name) && $this->pureLval($e->obj),
            default => false,
        };
    }

    private function issetCond(A\Isset_ $e): string
    {
        $parts = [];
        foreach ($e->vars as $v) {
            if ($v instanceof A\Variable && $v->name === 'this') {
                // isset($this): false outside an object (a file included from a function, a static method)
                $parts[] = match ($this->scope->thisC) {
                    null => 'false',
                    'phpn_scope_this(sc)' => '(sc->self.t == T_OBJECT)',
                    'phpn_closure_this(self_)' => '(self_->this_.t == T_OBJECT)',
                    default => '(' . $this->scope->thisC . '.t == T_OBJECT)',
                };
            } elseif ($v instanceof A\Variable) {
                $parts[] = '(' . $this->var($v->name) . '.t != T_NULL)';
            } elseif ($v instanceof A\Index && $v->key !== null) {
                $kc = $this->keyConst($v->key);
                $parts[] = $kc !== null ? 'phpn_isset_dim_k(' . $this->quiet($v->base) . ", $kc)"
                    : 'phpn_isset_dim(' . $this->quiet($v->base) . ', ' . $this->expr($v->key) . ')';
            } elseif ($v instanceof A\PropFetch) {
                [$pre, $n, $len] = $this->propName($v->name);
                $o = $this->tmp();
                $parts[] = "({ Value $o = " . $this->quiet($v->obj) . "; {$pre}phpn_prop_isset($o, $n, $len, NULL, " . $this->scopeC() . '); })';
            } elseif ($v instanceof A\StaticPropFetch) {
                $parts[] = '(' . $this->quiet($v) . '.t != T_NULL)';
            } elseif ($v instanceof A\VarVar) {
                $parts[] = '(' . $this->quiet($v) . '.t != T_NULL)';
            } elseif ($v instanceof A\Index) {
                $this->error('Cannot use [] for reading', $v);
            } else {
                $this->error('Cannot use isset() on the result of an expression (you can use "null !== expression" instead)', $v);
            }
        }
        return count($parts) === 1 ? $parts[0] : '(' . implode(' && ', $parts) . ')';
    }

    /** The value of a scalar literal (true in $ok), for constant arrays */
    private static function scalarConst(A\Expr $v, ?bool &$ok): mixed
    {
        $ok = true;
        if ($v instanceof A\StrLit || $v instanceof A\IntLit || $v instanceof A\BoolLit) {
            return $v->value;
        }
        if ($v instanceof A\FloatLit && is_finite($v->value)) {
            return $v->value;
        }
        if ($v instanceof A\NullLit) {
            return null;
        }
        if ($v instanceof A\Unary && $v->op === '-' && ($v->expr instanceof A\IntLit || $v->expr instanceof A\FloatLit) && is_finite((float)$v->expr->value)) {
            return -$v->expr->value;
        }
        $ok = false;
        return null;
    }

    /**
     * The value of an array literal made only of scalar literals (nested arrays included), or null. $leaves counts
     * its scalar elements.
     */
    private static function constArray(A\ArrayLit $e, int &$leaves): ?array
    {
        $out = [];
        foreach ($e->items as $item) {
            if ($item === null || $item->unpack) {
                return null;
            }
            $k = $item->key;
            if ($k !== null && !$k instanceof A\StrLit && !$k instanceof A\IntLit) {
                return null;
            }
            $v = $item->value;
            if ($v instanceof A\ArrayLit) {
                $val = self::constArray($v, $leaves);
                if ($val === null) {
                    return null;
                }
            } else {
                $val = self::scalarConst($v, $ok);
                if (!$ok) {
                    return null;
                }
            }
            $leaves++;
            if ($k === null) {
                $out[] = $val;
            } else {
                $out[$k->value] = $val;
            }
        }
        return $out;
    }

    /**
     * An array literal with constant keys whose values are mostly constant: [value with null in place of the other
     * values, [[key, value expression], ...] in source order, number of constant scalars], or null. A key that
     * appears twice (the later one would decide the value) makes it null.
     */
    private static function blobPlan(A\ArrayLit $e): ?array
    {
        $out = [];
        $patches = [];
        $leaves = 0;
        $seen = [];
        $patched = [];
        foreach ($e->items as $item) {
            if ($item === null || $item->unpack) {
                return null;
            }
            $k = $item->key;
            if ($k !== null && !$k instanceof A\StrLit && !$k instanceof A\IntLit) {
                return null;
            }
            $v = $item->value;
            $val = null;
            $const = false;
            if ($v instanceof A\ArrayLit) {
                $sub = 0;
                $val = self::constArray($v, $sub);
                $const = $val !== null;
                $leaves += $const ? $sub : 0;
            } else {
                $val = self::scalarConst($v, $ok);
                $const = $ok;
                $leaves += (int)$ok;
            }
            if ($k === null) {
                $out[] = $const ? $val : null;
                $key = array_key_last($out);
            } else {
                $out[$k->value] = $const ? $val : null;
                $key = array_key_first([$k->value => true]); // "12" is the key 12, as in PHP
            }
            if (isset($seen[$key]) && isset($patched[$key])) {
                return null; // a later item would replace a value set by a patch
            }
            $seen[$key] = true;
            if (!$const) {
                $patches[] = [$key, $v];
                $patched[$key] = true;
            }
        }
        return [$out, $patches, $leaves];
    }

    /** a source location as the runtime keeps it (phpn_line): file index << 18 | line (runtime/phpn.h PHPN_LOC_SHIFT) */
    public static function loc(int $fileIdx, int $line): int
    {
        return (($fileIdx < (1 << 14) ? $fileIdx : 0) << 18) | min(max($line, 0), (1 << 18) - 1);
    }

    /** set while the build expression of a constant array is generated */
    private bool $noConstArray = false;

    /** @var array<string, int> constant array literals (serialized value => index in CA[]), built once */
    private array $constArrays = [];

    private function arrayLit(A\ArrayLit $e): string
    {
        $hasRef = false;
        foreach ($e->items as $it) {
            if ($it !== null && $it->byRef && !isset($this->lenientFiles[$e->fileIdx])) {
                $hasRef = true; // package code: ['k' => &$x] stores a copy (the element and $x do not stay linked)
            }
        }
        $n = count($e->items);
        if ($n === 0) {
            return 'phpn_arr_empty()';
        }
        // an array of constants only (['html', 'js'], ['a' => 1, 'b' => [2, 3]]): built the first time it is
        // evaluated and shared after that, as PHP shares immutable arrays (runtime/phpn.c phpn_const_arr())
        $leaves = 0;
        if (!$this->noConstArray && ($cv = self::constArray($e, $leaves)) !== null) {
            $key = serialize($cv);
            $i = $this->constArrays[$key] ??= count($this->constArrays);
            $this->noConstArray = true;
            $build = $this->arrayLit($e);
            $this->noConstArray = false;
            return "(CA[$i].t == T_ARRAY ? CA[$i] : phpn_const_arr(&CA[$i], $build))";
        }
        // a large constant array (locale and config files): its serialized form is far less C to compile than one
        // call per element; small literals and those in the program's own code keep the direct form (faster to build at run time)
        // values that are not constant (closures, calls) are set after it, in source order
        if (!$hasRef && $n >= 4 && ($plan = self::blobPlan($e)) !== null) {
            [$v, $patches, $leaves] = $plan;
            if (($leaves >= 256 || ($leaves >= 16 && isset($this->lenientFiles[$e->fileIdx]))) && count($patches) * 4 <= $leaves) {
                $s = serialize($v);
                $blob = 'phpn_const_blob(' . $this->cStr($s) . ', ' . strlen($s) . ')';
                if ($patches === []) {
                    return $blob;
                }
                $t = $this->tmp();
                $code = "({ Value $t = $blob; ";
                foreach ($patches as [$key, $val]) {
                    $kc = is_int($key) ? "phpn_int($key)" : $this->strConst($key);
                    $code .= "phpn_lit_set(&$t, $kc, " . $this->copyExpr($val) . '); ';
                }
                return $code . "phpn_tmp_take(&$t); })";
            }
        }
        // every key a constant string, no two the same (['id' => $id, 'name' => $n]): the index of the hash table is
        // the same each time, so it is made once (runtime/phpn.c phpn_arr_shape()) and copied
        if (!$hasRef && $n <= 64 && ($shape = $this->shapeLit($e)) !== null) {
            return $shape;
        }
        $t = $this->tmp();
        $code = "({ Value $t = phpn_arr($n); ";
        foreach ($e->items as $item) {
            if ($item === null) {
                $this->error('Cannot use empty array elements in arrays', $e);
            }
            if ($item->unpack) {
                $code .= "phpn_lit_spread(&$t, " . $this->expr($item->value) . '); ';
            } elseif ($hasRef && $item->byRef) {
                $sp = $this->refSourcePtr($item->value, $item);
                $code .= $item->key === null ? "phpn_lit_ref(&$t, PHPN_NULL, false, $sp); "
                    : '{ Value ' . ($k = $this->tmp()) . ' = ' . $this->expr($item->key) . "; phpn_lit_ref(&$t, $k, true, $sp); } ";
            } elseif ($item->key === null) {
                $code .= "phpn_lit_push(&$t, " . $this->copyExpr($item->value) . '); ';
            } elseif (($kc = $this->keyConst($item->key)) !== null) {
                $code .= "phpn_lit_set_k(&$t, $kc, " . $this->copyExpr($item->value) . '); ';
            } else {
                $k = $this->tmp();
                $code .= "{ Value $k = " . $this->expr($item->key) . "; phpn_lit_set(&$t, $k, " . $this->copyExpr($item->value) . '); } ';
            }
        }
        return $code . "phpn_tmp_take(&$t); })";
    }

    /** @var int the shapes of array literals with constant string keys (SH<n>) */
    private int $shapeN = 0;

    /** an array literal whose keys are distinct constant strings (not integer-like): built by phpn_arr_shape() */
    private function shapeLit(A\ArrayLit $e): ?string
    {
        $keys = [];
        foreach ($e->items as $item) {
            if ($item === null || $item->unpack || $item->byRef || !$item->key instanceof A\StrLit
                || isset($keys[$item->key->value]) || $this->keyConst($item->key) === null) {
                return null;
            }
            $keys[$item->key->value] = true;
        }
        $n = count($e->items);
        $v = $this->tmp();
        $kidx = [];
        $code = "({ Value {$v}[$n]; ";
        foreach ($e->items as $i => $item) {
            $kidx[] = (int)substr($this->strConst($item->key->value), 2, -1);
            $code .= "{$v}[$i] = " . $this->copyExpr($item->value) . '; ';
        }
        $sh = 'SH' . ++$this->shapeN;
        $this->cacheDecls[] = "static const uint32_t {$sh}k[] = {" . implode(', ', $kidx) . "}; static PShape $sh = {" . $n . ", 0, NULL, {$sh}k};";
        $t = $this->tmp();
        return $code . "Value $t = phpn_arr_shape(&$sh, K, KH, $v); phpn_tmp_take(&$t); })";
    }

    /** Pointer to a writable location (Value*) */
    /** $rw: the location is read too ($a[k] += v, $a[k]++): a missing key warns */
    /** @param int $strOp for the outermost element: the operation that is an Error on a string offset (phpn_stroff_chk()) */
    private function lvalPtr(A\Expr $e, bool $rw = false, int $strOp = 0): string
    {
        if ($e instanceof A\Variable) {
            if ($e->name === 'this') {
                // base of $this[] = $x (ArrayAccess): writes go through the object handle, a pointer to a copy is enough
                return '(&(Value[1]){' . $this->var('this') . '}[0])';
            }
            return $this->var($e->name, 'ptr');
        }
        if ($e instanceof A\Index) {
            $base = $this->lvalPtr($e->base, $rw && $e->key !== null);
            if ($strOp !== 0 && $e->key !== null) {
                $base = "phpn_stroff_chk($base, $strOp)";
            }
            if ($e->key === null) {
                return "phpn_dim_append_w($base)";
            }
            if (($kc = $this->keyConst($e->key)) !== null) {
                return ($rw ? 'phpn_dim_rw_k' : 'phpn_dim_w_k') . "($base, $kc)";
            }
            if ($rw) {
                return "phpn_dim_rw($base, " . $this->expr($e->key) . ')';
            }
            return "phpn_dim_w($base, " . $this->expr($e->key) . ')';
        }
        if ($e instanceof A\PropFetch) {
            return $this->propPtr($e, $rw);
        }
        if ($e instanceof A\StaticPropFetch) {
            return $this->staticPropPtr($e, 2);
        }
        if ($e instanceof A\VarVar) {
            return $this->varVarPtr($e, true);
        }
        if (self::isCallExpr($e)) {
            // f()[$k] = $v: writes go to the storage f() returned by reference, or to a temporary copy of its value
            if ($e instanceof A\Call && $e->fallback === null && strtolower(ltrim($e->name, '\\')) === 'strlen') {
                $this->error('Cannot use result of built-in function in write context', $e);
            }
            return $this->callRefPtr($e, 0);
        }
        $this->error('Cannot use temporary expression in write context', $e);
    }

    /** @var A\IncludeUnit[] */
    private array $units = [];

    /**
     * The variables of the current scope for code that runs in it by name (a dynamic include, eval()): a C expression
     * for a PhpnScope* (names and pointers of every variable, and $this).
     */
    private function scopeDesc(): string
    {
        $names = [];
        $ptrs = [];
        foreach ($this->scope->vars as $name => $_) {
            if (isset($this->scope->kinds[$name])) {
                throw new TypedEscape($this->scope->typeKey, (string)$name);
            }
            $names[] = $this->cStr((string)$name);
            $ptrs[] = $this->scope->vars[$name]['ptr'];
        }
        $n = count($names);
        $namesC = $n ? '(const char *const[]){' . implode(', ', $names) . '}' : 'NULL';
        $ptrsC = $n ? '(Value *[]){' . implode(', ', $ptrs) . '}' : 'NULL';
        $this_ = $this->scope->thisC !== null && !$this->scope->dynScope ? $this->scope->thisC : '((Value){.t = T_UNDEF})';
        $clsC = $this->scope->thisC === 'phpn_scope_this(sc)' ? 'sc->cls'
            : ($this->scope->scopeExprC ?? ($this->scope->cls !== null ? "&{$this->scope->cls->cname}" : 'NULL'));
        return "&(PhpnScope){{$n}, $namesC, $ptrsC, $this_, $clsC}";
    }

    /**
     * An IncludeUnit as `static Value iu_N(PhpnScope *sc)`: every variable of the file is a pointer to the caller's
     * variable of the same name (or to a new one), so the code reads and writes the caller's variables as include and
     * eval() do in PHP. A unit that cannot be compiled throws Error when it runs.
     */
    private function genIncludeUnit(int $i, A\IncludeUnit $u): void
    {
        $cname = "iu_$i";
        $this->protos[] = "static Value $cname(PhpnScope *sc);";
        if ($u->onceId !== null) {
            $flag = "inc_once_{$u->onceId}";
            $this->staticDecls[$flag] = "static bool $flag;";
        }
        $np = count($this->protos);
        $nd = count($this->defs);
        $what = $u->evalCode !== null ? 'eval()' : "include of '{$u->path}'";
        $err = $u->error;
        if ($err === null) {
            try {
                $this->scope = new Scope('func', $u->evalCode !== null ? 'eval' : 'include');
                $this->liveTemps = [];
                $this->tryStack = [];
                $this->includeStack = [];
                $this->loops = [];
                $info = $this->collectScope($u->stmts);
                foreach ($info['globals'] as $name => $_) {
                    $this->bindGlobal((string)$name);
                }
                foreach ($info['statics'] as $name => $_) {
                    $this->bindStatic((string)$name, $cname);
                }
                $decls = [];
                foreach ($info['vars'] as $name => $_) {
                    $name = (string)$name;
                    if (isset($info['globals'][$name]) || isset($info['statics'][$name])) {
                        continue;
                    }
                    $c = 'v_' . self::mangle($name);
                    $this->scope->vars[$name] = ['lv' => "(*$c)", 'ptr' => $c, 'local' => false, 'boxed' => true];
                    $decls[] = "Value *$c = phpn_scope_var(sc, " . $this->cStr($name) . ');';
                }
                $this->scope->thisC = 'phpn_scope_this(sc)';
                $this->out = [];
                $this->indent = 1;
                foreach ($decls as $d) {
                    $this->emit($d);
                }
                $body = $this->includeBlock(new A\IncludeBlock($u->stmts, null, $u->path, false, $u->evalCode !== null));
                $this->emit("return $body;");
                $this->defs[] = "static Value $cname(PhpnScope *sc) {\n    (void)sc;\n" . implode("\n", $this->out) . "\n}\n";
                return;
            } catch (CompileError $e) {
                $err = $e->getMessage();
                array_splice($this->protos, $np);
                array_splice($this->defs, $nd);
            }
        }
        $this->stubbed[] = "$what: $err";
        $this->defs[] = "static Value $cname(PhpnScope *sc) {\n    (void)sc;\n    phpn_throwf(&cls_Error, \"%s\", "
            . $this->cStr("$what cannot run: $err") . ");\n}\n";
    }

    /**
     * $$name: looked up among the variables of the scope (all known at compile time). A name that is not one
     * of them reads as null with a warning; a write to it goes to a temporary (the variable is not created).
     */
    private function varVarPtr(A\VarVar $e, bool $write): string
    {
        $names = [];
        $ptrs = [];
        foreach ($this->scope->vars as $name => $_) {
            if (isset($this->scope->kinds[$name])) {
                throw new TypedEscape($this->scope->typeKey, (string)$name);
            }
            $names[] = $this->cStr((string)$name);
            $ptrs[] = $this->scope->vars[$name]['ptr'];
        }
        if ($this->scope->thisC !== null && !$this->scope->dynScope) {
            $names[] = $this->cStr('this');
            $ptrs[] = "(&(Value[1]){{$this->scope->thisC}}[0])";
        }
        $n = count($names);
        $namesC = $n ? '(const char *const[]){' . implode(', ', $names) . '}' : 'NULL';
        $ptrsC = $n ? '(Value *[]){' . implode(', ', $ptrs) . '}' : 'NULL';
        return 'phpn_varvar(' . $this->expr($e->name) . ", $n, $namesC, $ptrsC, " . ($write ? 'true' : 'false') . ')';
    }

    /** Write the given C value to a target (variable, index or [list]) */
    private function assignTo(A\Expr $target, string $cval): string
    {
        if ($target instanceof A\Variable) {
            if (($this->scope->vars[$target->name]['boxed'] ?? false) && $target->name !== 'this') {
                // a variable used by reference may be bound to a typed property
                return 'phpn_rassign(' . $this->var($target->name, 'ptr') . ", $cval, " . ($this->isStrict($target) ? 'true' : 'false') . ')';
            }
            return 'phpn_assign(' . $this->var($target->name, 'ptr') . ", $cval)";
        }
        if ($target instanceof A\PropFetch && $this->thisSlot($target, true) === null) {
            return $this->propAssign($target, $cval);
        }
        if ($target instanceof A\PropFetch && is_string($target->name)) {
            [$slot, $p] = $this->scope->cls->findProp($target->name, $this->scope->cls);
            if ($p['type'] !== null) {
                $ty = $this->withClassScope($p['decl'], fn () => $this->typeC($p['type']));
                $strict = $this->isStrict($target) ? 'true' : 'false';
                $cval = "phpn_prop_check($cval, $ty, $strict, " . $this->cStr($p['decl']->name()) . ', ' . $this->cStr($p['name']) . ')';
            }
        }
        if ($target instanceof A\Index) {
            $t = $this->tmp();
            $base = $this->lvalPtr($target->base);
            if ($target->key === null) {
                return "({ Value $t = $cval; phpn_dim_append_assign($base, $t); })";
            }
            if (($kc = $this->keyConst($target->key)) !== null) {
                return "({ Value $t = $cval; phpn_dim_assign_k($base, $kc, $t); })";
            }
            return "({ Value $t = $cval; phpn_dim_assign($base, " . $this->expr($target->key) . ", $t); })";
        }
        if ($target instanceof A\StaticPropFetch) {
            $t = $this->tmp();
            $strict = $this->isStrict($target) ? 'true' : 'false';
            [, $type, $decl] = $this->staticPropInfo($target, true);
            if ($type !== null) {
                // a typed static property
                $ty = $this->withClassScope($decl, fn () => $this->typeC($type));
                $cval = "phpn_prop_check($cval, $ty, $strict, " . $this->cStr($decl->name()) . ', ' . $this->cStr($target->name) . ')';
            }
            return "({ Value $t = $cval; phpn_rassign(" . $this->staticPropPtr($target, 1) . ", $t, $strict); })";
        }
        if ($target instanceof A\PropFetch || $target instanceof A\VarVar) {
            $t = $this->tmp();
            return "({ Value $t = $cval; phpn_assign(" . $this->lvalPtr($target) . ", $t); })";
        }
        if ($target instanceof A\ArrayLit) {
            return $this->destructure($target, $cval);
        }
        $this->error('Assignments can only happen to writable values', $target);
    }

    /** a list() / [...] assignment target with a by-reference item (at any depth) */
    private static function listHasRef(A\ArrayLit $l): bool
    {
        foreach ($l->items as $item) {
            if ($item !== null && ($item->byRef || ($item->value instanceof A\ArrayLit && self::listHasRef($item->value)))) {
                return true;
            }
        }
        return false;
    }

    /** [&$a, [$b, &$c]] = <storage $ptr> (Value*): by-reference items bind to the elements, the others get copies */
    private function destructureRef(A\ArrayLit $target, string $ptr): string
    {
        $s = $this->tmp();
        $code = "({ Value *$s = $ptr; ";
        $idx = 0;
        $keyed = null;
        foreach ($target->items as $item) {
            if ($item === null) {
                $idx++;
                continue;
            }
            $isKeyed = $item->key !== null;
            if ($keyed !== null && $keyed !== $isKeyed) {
                $this->error('Cannot mix keyed and unkeyed array entries in assignments', $target);
            }
            $keyed = $isKeyed;
            $k = $this->tmp();
            $code .= "Value $k = " . ($isKeyed ? $this->expr($item->key) : "phpn_int({$idx})") . '; ';
            $idx++;
            if ($item->byRef) {
                $code .= $this->bindRef($item->value, "phpn_dim_ref($s, $k)", $item) . '; ';
            } elseif ($item->value instanceof A\ArrayLit && self::listHasRef($item->value)) {
                $code .= $this->destructureRef($item->value, "phpn_dim_w($s, $k)") . '; ';
            } elseif ($item->value instanceof A\ArrayLit) {
                $code .= $this->destructure($item->value, "phpn_dim_get(*$s, $k)") . '; ';
            } else {
                $code .= $this->assignTo($item->value, "phpn_copy(phpn_dim_get(*$s, $k))") . '; ';
            }
        }
        return $code . "*$s; })";
    }

    private function destructure(A\ArrayLit $target, string $cval): string
    {
        $s = $this->tmp();
        $code = "({ Value $s = $cval; ";
        $idx = 0;
        $keyed = null;
        foreach ($target->items as $item) {
            if ($item === null) {
                $idx++;
                continue;
            }
            if ($item->byRef && !isset($this->lenientFiles[$target->fileIdx])) {
                $this->error('References (&) in list() are not supported yet', $item);
            }
            $isKeyed = $item->key !== null;
            if ($keyed !== null && $keyed !== $isKeyed) {
                $this->error('Cannot mix keyed and unkeyed array entries in assignments', $target);
            }
            $keyed = $isKeyed;
            $key = $isKeyed ? $this->expr($item->key) : "phpn_int({$idx})";
            $idx++;
            $code .= $this->assignTo($item->value, "phpn_copy(phpn_dim_get($s, $key))") . '; ';
        }
        return $code . "$s; })";
    }

    private function assign(A\Assign $a): string
    {
        if ($a->op === null && $a->target instanceof A\Variable && isset($this->scope->owned[$a->target->name])) {
            return $this->ownAssign($a->target->name, $a->value);
        }
        if ($a->op === null && $a->target instanceof A\Index && $a->target->base instanceof A\Variable
            && isset($this->scope->ownedArr[$a->target->base->name])) {
            return $this->ownDimAssign($a->target, $a->value);
        }
        if ($a->op === null) {
            if ($a->target instanceof A\ArrayLit) {
                if (self::listHasRef($a->target) && !isset($this->lenientFiles[$a->target->fileIdx])) {
                    // [&$x, 'k' => &$y] = $arr: the elements of the source become references
                    $src = self::isWritable($a->value) ? $this->lvalPtr($a->value)
                        : (self::isCallExpr($a->value) ? $this->callRefPtr($a->value, 3) : 'phpn_retref_box(' . $this->expr($a->value) . ')');
                    return $this->destructureRef($a->target, $src);
                }
                return $this->destructure($a->target, $this->expr($a->value));
            }
            $t = $a->target;
            $v = $a->value;
            if ($t instanceof A\Index && $t->base instanceof A\Variable && $v instanceof A\Variable && $v->name !== $t->base->name
                && $v->name !== 'this' && $t->base->name !== 'this' && ($this->scope->vars[$v->name]['boxed'] ?? false)
                && ($this->scope->vars[$t->base->name]['boxed'] ?? false) && ($t->key === null || $t->key instanceof A\StrLit || $t->key instanceof A\IntLit)) {
                // $a[] = $b where $b may be a reference to $a: as PHP, the array is fetched for writing before $b is read
                // (the array gets itself: a recursive array)
                $key = $t->key === null ? 'PHPN_NULL, false' : $this->expr($t->key) . ', true';
                return 'phpn_dim_assign_cv(' . $this->var($t->base->name, 'ptr') . ", $key, " . $this->var($v->name, 'ptr') . ')';
            }
            return $this->assignTo($a->target, $this->copyExpr($a->value));
        }
        if ($a->op === '??') {
            $cur = $this->tmp();
            return "({ Value $cur = " . $this->quiet($a->target) . "; $cur.t != T_NULL ? $cur : "
                . $this->assignTo($a->target, $this->copyExpr($a->value)) . '; })';
        }
        $r = $this->tmp();
        $p = $this->tmp();
        if ($a->op === '.' && $a->target instanceof A\Variable && !($this->scope->vars[$a->target->name]['boxed'] ?? false)) {
            $direct = $this->concatAssign($this->var($a->target->name, 'ptr'), $a->value);
            if ($direct !== null) {
                return $direct;
            }
        }
        $rhs = $this->expr($a->value);
        $fn = $a->op === '.' ? 'phpn_concat' : self::ARITH[$a->op];
        if ($this->isHookedFetch($a->target)) {
            return "({ Value $r = $rhs; " . $this->hookedRmw($a->target, fn ($cur) => "$fn($cur, $r)") . '; })';
        }
        // $obj[k] op= v: offsetGet(k), then offsetSet(k, result) (phpn_dim_rwop() and phpn_rw_end())
        $dimOp = $a->target instanceof A\Index;
        $ptr = fn () => $a->target instanceof A\PropFetch ? $this->propPtr($a->target, true)
            : ($dimOp ? ($a->target->key === null ? 'phpn_dim_rwop_append(' . $this->lvalPtr($a->target->base, true) . ')'
                : (($kc = $this->keyConst($a->target->key)) !== null
                    ? 'phpn_dim_rwop_k(' . $this->lvalPtr($a->target->base, true) . ", $kc)"
                    : 'phpn_dim_rwop(' . $this->lvalPtr($a->target->base, true) . ', ' . $this->expr($a->target->key) . ')'))
                : $this->lvalPtr($a->target, true));
        // the storage may be a reference bound to a typed property (a boxed variable, a property, an element)
        $checked = !($a->target instanceof A\Variable) || ($this->scope->vars[$a->target->name]['boxed'] ?? false);
        $strict = $this->isStrict($a) ? 'true' : 'false';
        // a property __get gives: the new value goes to __set (phpn_rw_end())
        $end = fn (string $res) => $dimOp || ($a->target instanceof A\PropFetch && $this->thisSlot($a->target, true) === null)
            ? "Value {$p}_r = $res; phpn_rw_end($p); {$p}_r;" : "$res;";
        if ($a->op === '.') {
            if ($checked) {
                return "({ Value $r = $rhs; Value *$p = " . $ptr() . '; ' . $end("phpn_rconcat_assign($p, $r, $strict)") . ' })';
            }
            if ($a->target instanceof A\Variable) {
                return 'phpn_concat_assign(' . $this->var($a->target->name, 'ptr') . ", $rhs)";
            }
            return "({ Value $r = $rhs; phpn_concat_assign(" . $ptr() . ", $r); })";
        }
        if ($a->target instanceof A\Variable && !$checked) {
            $lv = $this->var($a->target->name);
            return "({ Value $r = $rhs; $lv = $fn($lv, $r); })";
        }
        $info = $this->typedPropInfoC($a->target);
        if ($info !== null) { // a typed property checks the result
            return "({ Value $r = $rhs; Value *$p = " . $ptr() . '; ' . $end("(*$p = phpn_pchk($p, $fn(*$p, $r), $strict, $info))") . ' })';
        }
        return "({ Value $r = $rhs; Value *$p = " . $ptr() . '; ' . $end("(*$p = phpn_rchk($p, $fn(*$p, $r), $strict))") . ' })';
    }

    /**
     * For a read-modify-write of a property (after propPtr / lvalPtr of it): the C expression of its PPropInfo* for
     * phpn_pchk() / phpn_pchk_op() ('NULL': a static property found at run time), null when the target is no property
     */
    private function typedPropInfoC(A\Expr $target): ?string
    {
        return match (true) {
            $target instanceof A\PropFetch => ($slot = $this->thisSlot($target, true)) !== null
                ? '&' . $this->scope->thisC . ".o->cls->props[$slot]" : 'phpn_rw_prop',
            $target instanceof A\StaticPropFetch => $this->staticPropInfo($target),
            default => null,
        };
    }

    private function incDec(A\IncDec $e): string
    {
        $fn = $e->inc ? 'phpn_inc' : 'phpn_dec';
        if ($e->target instanceof A\Variable && !($this->scope->vars[$e->target->name]['boxed'] ?? false)) {
            $lv = $this->var($e->target->name);
            if ($e->prefix) {
                return "($lv = $fn($lv))";
            }
            $t = $this->tmp();
            return "({ Value $t = $lv; $lv = $fn($t); $t; })";
        }
        if ($this->isHookedFetch($e->target)) {
            return $this->hookedRmw($e->target, fn ($cur) => "$fn($cur)", !$e->prefix);
        }
        $p = $this->tmp();
        $ptr = $e->target instanceof A\PropFetch ? $this->propPtr($e->target, true) : $this->lvalPtr($e->target, true, 1);
        // a reference bound to a typed property: an int that overflows is an error
        $op = $e->inc ? 1 : 2;
        $strict = $this->isStrict($e) ? 'true' : 'false';
        $info = $this->typedPropInfoC($e->target); // the typed property itself (phpn_pchk_op)
        // a property __get gives: the new value goes to __set (phpn_rw_end())
        $end = $e->target instanceof A\PropFetch && $this->thisSlot($e->target, true) === null ? " phpn_rw_end($p);" : '';
        if ($info !== null) {
            $t = $this->tmp();
            return "({ Value *$p = $ptr; Value $t = *$p; *$p = phpn_pchk_op($p, $t, $fn($t), $strict, $op, $info);$end "
                . ($e->prefix ? "*$p" : $t) . '; })';
        }
        if ($e->prefix) {
            return $end === '' ? "({ Value *$p = $ptr; *$p = phpn_rchk_op($p, $fn(*$p), $strict, $op); })"
                : "({ Value *$p = $ptr; Value {$p}_r = *$p = phpn_rchk_op($p, $fn(*$p), $strict, $op);$end {$p}_r; })";
        }
        $t = $this->tmp();
        return "({ Value *$p = $ptr; Value $t = *$p; *$p = phpn_rchk_op($p, $fn($t), $strict, $op);$end $t; })";
    }

    private function constFetch(A\ConstFetch $e): string
    {
        $name = ltrim($e->name, '\\');
        if (!isset($this->userConsts[$name]) && $e->fallback !== null) {
            $name = $e->fallback;
        }
        if (isset($this->userConsts[$name])) {
            $c = $this->userConsts[$name];
            $r = "($c.t != T_UNDEF ? $c : phpn_const_dyn_get(" . $this->strConst($name) . '))';
            if (isset($this->deprecatedConsts[$name])) {
                $r = '({ phpn_user_deprecated(' . $this->cStr($this->deprecatedConsts[$name]) . "); $r; })";
            }
            return $r;
        }
        $c = Builtins::CONSTANTS[$name] ?? Builtins::CONSTANTS[strtoupper($name)] ?? null;
        if ($c === null) {
            if ($this->dynConsts || isset($this->lenientFiles[$e->fileIdx])) {
                // defined at run time (define() with a computed name), or package code: Error when reached
                $n = ltrim($e->name, '\\');
                return $e->fallback !== null && $n !== $e->fallback
                    ? 'phpn_const_dyn_get2(' . $this->strConst($n) . ', ' . $this->strConst($e->fallback) . ')'
                    : 'phpn_const_dyn_get(' . $this->strConst($name) . ')';
            }
            $this->error("Undefined constant \"$name\"", $e);
        }
        $r = is_array($c) ? $this->strConst($c[1]) : $c;
        if (isset(Builtins::DEPRECATED_CONSTANTS[$name]) && !$this->isLibFile($e->fileIdx)) {
            [$since, $msg] = Builtins::DEPRECATED_CONSTANTS[$name];
            $r = '(phpn_error(8192, ' . $this->cStr("Constant $name is deprecated since $since, $msg") . "), $r)";
        }
        return $r;
    }

    /** define(), defined(), constant() */
    private function constCall(string $lc, A\Call $e): string
    {
        $arg0 = $e->args[0]->value ?? null;
        $lit = $arg0 instanceof A\StrLit ? ltrim($arg0->value, '\\') : null;
        if ($lc === 'define') {
            $v = $this->tmp();
            $val = $this->copyExpr($e->args[1]->value);
            $dep = $lit !== null && ($m = self::constNameDeprecation($lit)) !== null && !$this->isLibFile($e->fileIdx)
                ? 'phpn_error(8192, ' . $this->cStr($m) . '); ' : '';
            if ($lit !== null && isset($this->userConsts[$lit])) {
                $c = $this->userConsts[$lit];
                $reg = '';
                return "({ Value $v = $val; {$dep}bool {$v}_ok = $c.t == T_UNDEF; if ({$v}_ok) { $c = $v;$reg } else phpn_warn(\"Constant %s already defined, this will be an error in PHP 9\", "
                    . $this->cStr($lit) . "); phpn_bool({$v}_ok); })";
            }
            if ($lit !== null) { // a built-in constant
                return "({ Value $v = $val; (void)$v; {$dep}phpn_warn(\"Constant %s already defined, this will be an error in PHP 9\", " . $this->cStr($lit) . '); phpn_bool(false); })';
            }
            return 'phpn_const_dyn_define(' . $this->expr($arg0) . ", $val, true)";
        }
        if (count($e->args) !== 1) {
            $this->error("$lc() expects exactly 1 argument, " . count($e->args) . ' given', $e);
        }
        if ($lc === 'defined') {
            if ($lit !== null && isset($this->userConsts[$lit])) {
                return 'phpn_bool(' . $this->userConsts[$lit] . '.t != T_UNDEF)';
            }
            if ($lit !== null && isset(Builtins::CONSTANTS[$lit])) {
                return 'phpn_bool(true)';
            }
            if ($lit !== null && !$this->dynConsts && !str_contains($lit, '::')) {
                return 'phpn_bool(false)';
            }
            return 'phpn_bool(phpn_const_dyn_defined(' . $this->expr($arg0) . '))';
        }
        // constant()
        if ($lit !== null && !str_contains($lit, '::') && (isset($this->userConsts[$lit]) || isset(Builtins::CONSTANTS[$lit]))) {
            $f = new A\ConstFetch($lit);
            $f->line = $e->line;
            $f->fileIdx = $e->fileIdx;
            return $this->constFetch($f);
        }
        return 'phpn_const_dyn_get(' . $this->expr($arg0) . ')';
    }

    /** constant(), defined() and define() with names computed at run time: the program's and the built-in constants */
    /** @var array<string, array{0: string, 1: A\Param[]}> C function => [display name, parameters] (ReflectionFunction) */
    private array $fnParams = [];
    private bool $usesFnParams = false;
    /** the program dumps values (var_dump(), print_r(), var_export()): the table also has what a Closure shows */
    private bool $dumpsClosures = false;
    /** @var array<string, string> C function of a function or closure (fw_*, cl_*) => its key for bindStatic() */
    private array $fnKeyOf = [];
    /** @var array<string, array<string, string>> bindStatic() key => static variable => its C storage */
    private array $fnStatics = [];
    /** @var array<string, true> built-in functions made into closures (strlen(...)): their fa_* wrappers get a row */
    private array $fccBuiltins = [];
    /** @var array<string, array{string, int}> closure C function => [file, line] where it is declared */
    private array $fnWhere = [];
    /** @var array<string, list<string>> closure C function => captured variables ("&x" by reference), for getClosureUsedVariables() */
    private array $fnUses = [];

    private function genFnInfos(): void
    {
        $rows = [];
        if ($this->usesFnParams || $this->dumpsClosures) {
            // only functions that were emitted (not those of stubbed package methods or of a discarded attempt)
            $defined = [];
            foreach ($this->defs as $d) {
                if (preg_match('/^static Value ((?:cl|fw)_\w+)\(/', $d, $m)) {
                    $defined[$m[1]] = true;
                }
            }
            foreach ($this->fnParams as $cfn => [$name, $params]) {
                if (!isset($defined[$cfn])) {
                    continue;
                }
                $t = 'NULL';
                if ($params) {
                    $t = "fnp_$cfn";
                    $cells = [];
                    foreach ($params as $p) {
                        $cells[] = $this->paramInfoC($p);
                    }
                    $this->defs[] = "static const PParamInfo {$t}[] = {" . implode(', ', $cells) . '};';
                }
                $uses = $this->fnUses[$cfn] ?? [];
                $u = 'NULL';
                if ($uses) {
                    $u = "fnu_$cfn";
                    $this->defs[] = "static const char *const {$u}[] = {" . implode(', ', array_map(fn ($n) => $this->cStr($n), $uses)) . '};';
                }
                $extra = '';
                if ($this->dumpsClosures || $this->closureWhere) {
                    [$file, $line] = $this->fnWhere[$cfn] ?? [null, 0];
                    $sv = $this->fnStatics[$this->fnKeyOf[$cfn] ?? ''] ?? [];
                    $sn = $ss = 'NULL';
                    if ($sv) {
                        $sn = "fns_$cfn";
                        $ss = "fnsv_$cfn";
                        $this->defs[] = "static const char *const {$sn}[] = {" . implode(', ', array_map(fn ($n) => $this->cStr((string)$n), array_keys($sv))) . '};';
                        $this->defs[] = "static Value *const {$ss}[] = {" . implode(', ', array_map(fn ($c) => "&$c", $sv)) . '};';
                    }
                    $extra = ', ' . ($file !== null ? $this->cStr($file) : 'NULL') . ", $line, $sn, $ss, " . count($sv);
                }
                $rows[] = "    {(PCallFn)$cfn, " . $this->cStr($name) . ", $t, " . count($params) . ", $u, " . count($uses) . "$extra},";
            }
        }
        if ($this->dumpsClosures) {
            // strlen(...): the parameters PHP declares (from the reflection of the PHP that runs the compiler)
            foreach (array_keys($this->fccBuiltins) as $bn) {
                try {
                    $rf = new \ReflectionFunction($bn);
                } catch (\ReflectionException) {
                    continue;
                }
                $cells = [];
                foreach ($rf->getParameters() as $rp) {
                    $cells[] = '{' . $this->cStr($rp->getName()) . ', ' . (($rp->isOptional() ? 1 : 0) | ($rp->isVariadic() ? 2 : 0)
                        | ($rp->isPassedByReference() ? 4 : 0)) . ', NULL}';
                }
                $t = 'NULL';
                if ($cells) {
                    $t = "fnp_fa_$bn";
                    $this->defs[] = "static const PParamInfo {$t}[] = {" . implode(', ', $cells) . '};';
                }
                $rows[] = "    {(PCallFn)fa_$bn, " . $this->cStr($bn) . ", $t, " . count($cells) . ', NULL, 0},';
            }
        }
        $this->defs[] = "const PUserFnInfo phpn_fn_infos[] = {\n" . implode("\n", $rows) . ($rows ? "\n" : "    {NULL, NULL, NULL, 0, NULL, 0}\n") . "};\n"
            . 'const int phpn_fn_infos_len = ' . count($rows) . ";\n";
    }

    private function genConstTable(): void
    {
        $rows = [];
        foreach ($this->userConsts as $name => $c) {
            $rows[] = '    {' . $this->cStr((string)$name) . ", &$c},";
        }
        $this->defs[] = "const PhpnConstSlot phpn_const_slots[] = {\n" . implode("\n", $rows) . ($rows ? "\n" : "    {NULL, NULL}\n") . "};\n"
            . 'const int phpn_const_slots_len = ' . count($rows) . ";\n";
        $body = '';
        // the eval() interpreter looks every constant up by name (runtime/mod_interp.c const_fetch())
        if ($this->dynConsts || in_array('interp', $this->modules, true)) {
            // integer constants are data (names packed in one string, values in an array): smaller than code
            $names = '';
            $ints = [];
            foreach (Builtins::CONSTANTS as $name => $c) {
                if (is_string($c) && preg_match('/^phpn_int\((-?\d+)\)$/', $c, $m)) {
                    $names .= $name . "\0";
                    $ints[] = $m[1] . 'LL';
                    continue;
                }
                $body .= '    if (len == ' . strlen($name) . ' && memcmp(name, ' . $this->cStr($name) . ', ' . strlen($name) . ') == 0) return '
                    . (is_array($c) ? $this->strConst($c[1]) : $c) . ";\n";
            }
            if ($ints) {
                $body = '    static const char names[] = ' . $this->cStr($names) . ";\n"
                    . '    static const int64_t vals[] = {' . implode(',', $ints) . "};\n"
                    . "    const char *p = names;\n"
                    . "    for (size_t i = 0; i < sizeof vals / sizeof vals[0]; i++) {\n"
                    . "        size_t l = strlen(p);\n"
                    . "        if (l == len && memcmp(p, name, len) == 0) return phpn_int(vals[i]);\n"
                    . "        p += l + 1;\n"
                    . "    }\n" . $body;
            }
        }
        $this->defs[] = "static Value phpn_builtin_const(const char *name, size_t len) {\n    (void)name; (void)len;\n$body    Value u = PHPN_NULL; u.t = T_UNDEF; return u;\n}\n";
    }

    /* ---------------- calls ---------------- */

    /** calls whose #[\Deprecated] deprecation is already emitted (call() is entered again for the call itself) */
    private array $deprecatedDone = [];

    /** a file of phpn's own library (lib/, src/): its calls of deprecated functions give no deprecation */
    private function isLibFile(int $fileIdx): bool
    {
        $file = (string)($this->files[$fileIdx] ?? '');
        $root = dirname(__DIR__, 2);
        return str_starts_with($file, "$root/lib/") || str_starts_with($file, "$root/src/");
    }

    private function call(A\Call $e): string
    {
        $name = ltrim($e->name, '\\');
        $lc = strtolower($name);
        if ($e->fallback !== null && !isset($this->functions[$lc])) {
            $name = $e->fallback;
            $lc = strtolower($name);
        }
        $hasSpread = false;
        foreach ($e->args as $a) {
            $hasSpread = $hasSpread || $a->unpack;
        }
        if (in_array($lc, ['define', 'defined', 'constant'], true) && !isset($this->functions[$lc])) {
            return $this->constCall($lc, $e);
        }
        if (isset(Builtins::DEPRECATED[$lc]) && !isset($this->deprecatedDone[spl_object_id($e)])
            && (!isset($this->functions[$lc]) || $this->isLibFile($this->functions[$lc]->fileIdx)) && !$this->isLibFile($e->fileIdx)) {
            // a function PHP declares #[\Deprecated]: the deprecation when the call starts, after its arguments
            $this->deprecatedDone[spl_object_id($e)] = true;
            [$since, $msg] = Builtins::DEPRECATED[$lc];
            $text = "Function $lc() is deprecated since $since" . ($msg !== '' ? ", $msg" : '');
            $n = count($e->args);
            $last = $n > 0 ? $e->args[$n - 1] : null;
            $fn = $this->functions[$lc] ?? null;
            $lastRef = isset(Builtins::REF_FUNCS[Builtins::resolve($lc)])
                || ($fn !== null && ($fn->params[min($n - 1, count($fn->params) - 1)] ?? null)?->byRef);
            if ($last !== null && !$last->unpack && $last->name === null && !$lastRef && !$last->value instanceof A\DefaultArg) {
                $after = new A\Call('__phpn_after_args', [new A\Arg($last->value), new A\Arg(new A\StrLit($text))]);
                $after->line = $last->value->line ?: $e->line;
                $after->fileIdx = $e->fileIdx;
                $e2 = clone $e;
                $e2->args[$n - 1] = new A\Arg($after);
                $this->deprecatedDone[spl_object_id($e2)] = true;
                return $this->call($e2);
            }
            return '(phpn_error(8192, ' . $this->cStr($text) . '), ' . $this->call($e) . ')';
        }
        if ($lc === '__phpn_after_args') {
            $t = $this->tmp();
            return "({ Value $t = " . $this->expr($e->args[0]->value) . '; phpn_error(8192, ' . $this->cStr($e->args[1]->value->value) . "); $t; })";
        }
        if (($lc === 'get_included_files' || $lc === 'get_required_files') && count($e->args) === 0) {
            return 'phpn_included_files(' . $this->cStr($this->file) . ')';
        }
        if ($lc === 'get_class' && count($e->args) === 0) {
            // (deprecated since PHP 8.3; outside a class an Error when it runs)
            $line = $e->line ? 'phpn_line = ' . self::loc($e->fileIdx, $e->line) . '; ' : '';
            $dep = "{$line}phpn_error(8192, \"Calling get_class() without arguments is deprecated\"); ";
            if ($this->scope->cls === null && $this->lateErrors) {
                return "({ {$line}phpn_throwf(&cls_Error, \"get_class() without arguments must be called from within a class\"); PHPN_NULL; })";
            }
            $name = $this->strConst($this->scope->cls?->name() ?? $this->error('get_class() without arguments must be called from within a class', $e));
            return "({ $dep$name; })";
        }
        if ($lc === 'get_called_class') {
            return 'phpn_class_name(' . $this->calledC($e) . ')';
        }
        if ($lc === 'get_object_vars' && count($e->args) === 1) {
            return 'phpn_get_object_vars(' . $this->expr($e->args[0]->value) . ', ' . $this->scopeC() . ')';
        }
        if ($lc === 'assert' && !isset($this->functions[$lc])) {
            return $this->assertCall($e);
        }
        if ($lc === 'extension_loaded' && !isset($this->functions[$lc])) {
            if (count($e->args) !== 1 || !($e->args[0]->value instanceof A\StrLit)) {
                $this->error('extension_loaded() requires a string literal', $e);
            }
            return 'phpn_bool(' . (Builtins::hasExtension($e->args[0]->value->value) ? 'true' : 'false') . ')';
        }
        if (in_array($lc, ['func_get_args', 'func_num_args', 'func_get_arg'], true) && !isset($this->functions[$lc])) {
            return $this->funcArgsCall($lc, $e);
        }
        if ($lc === 'gc_collect_cycles' && !isset($this->functions[$lc]) && !$e->args) {
            // from a clean point: the stale slots below this frame and the registers do not keep a cycle alive
            $w = $this->liveWords();
            return 'phpn_int((int64_t)PHPN_GC_CYCLES_L(' . $w . '))';
        }
        if ($lc === 'extract' && !isset($this->functions[$lc]) && count($e->args) >= 1 && count($e->args) <= 3
            && !array_filter($e->args, fn ($a) => $a->unpack || $a->name !== null)) {
            // the variables are all known at compile time: extract() assigns those of the scope the array names
            $flags = isset($e->args[1]) ? $this->expr($e->args[1]->value) : 'phpn_int(0)';
            $prefix = isset($e->args[2]) ? $this->expr($e->args[2]->value) : 'PHPN_NULL';
            return 'phpn_extract(' . $this->expr($e->args[0]->value) . ", $flags, $prefix, " . $this->scopeDesc() . ')';
        }
        if ($lc === 'compact' && !isset($this->functions[$lc]) && !array_filter($e->args, fn ($a) => $a->name !== null)) {
            // the scope's variables are all known at compile time: compact() reads those the arguments name
            $a = $this->callArgs($e->args);
            return self::wrap($a['pre'], "phpn_compact({$a['argc']}, {$a['argv']}, " . $this->scopeDesc() . ')');
        }
        if ($lc === 'get_defined_vars' && !isset($this->functions[$lc]) && count($e->args) === 0) {
            // the scope's variables are all known at compile time
            return 'phpn_get_defined_vars(' . $this->scopeDesc() . ')';
        }
        if (in_array($lc, ['compact', 'extract', 'get_defined_vars', 'eval'], true)) {
            $this->error("$name() is not supported by the compiler", $e);
        }
        if (isset($this->functions[$lc])) {
            if ($hasSpread && !array_filter($e->args, fn ($a) => $a->name !== null)) {
                // (through the function table: string keys of the unpacked array bind parameters by name)
                $cv = new A\CallValue(new A\StrLit($this->functions[$lc]->name), $e->args);
                $cv->line = $e->line;
                $cv->fileIdx = $e->fileIdx;
                return $this->expr($cv);
            }
            return $this->userCall($this->functions[$lc], $e);
        }
        $bn = Builtins::resolve($lc);
        if ($bn === 'call_user_func' && $e->args
            && $e->args[0]->name === null && !$e->args[0]->unpack && array_filter($e->args, fn ($a) => $a->name !== null)) {
            // named arguments for the callable: call_user_func_array($f, [positional..., 'name' => value])
            $items = [];
            foreach (array_slice($e->args, 1) as $a) {
                $items[] = new A\ArrayItem($a->name === null ? null : new A\StrLit($a->name), $a->value, $a->unpack);
            }
            $arr = new A\ArrayLit($items);
            $arr->line = $e->line;
            $arr->fileIdx = $e->fileIdx;
            $call = new A\Call($lc === 'forward_static_call' ? 'forward_static_call_array' : 'call_user_func_array', [$e->args[0], new A\Arg($arr)]);
            $call->line = $e->line;
            $call->fileIdx = $e->fileIdx;
            return $this->expr($call);
        }
        if (isset(Builtins::REF_FUNCS[$bn])) {
            return $this->refBuiltinCall($bn, $e);
        }
        if ($this->builtinMeta($bn) !== null) {
            return $this->builtinCall($bn, $e);
        }
        return $this->undefinedFunction($name, $e);
    }

    /**
     * assert(): compiled out as in production PHP (zend.assertions = -1, the default), the assertion not evaluated;
     * with zend.assertions >= 0 at build time (Driver::$ini), evaluated while zend.assertions is 1. Without a
     * description the message is the assertion as PHP prints it back: "assert($a > 0)".
     */
    private function assertCall(A\Call $e): string
    {
        if (!$this->assertionsCompiled()) {
            return 'phpn_bool(true)';
        }
        $args = array_values(array_filter($e->args, fn ($a) => !$a->value instanceof A\DefaultArg));
        if (!$args || count($args) > 2 || $args[0]->unpack) {
            $this->checkArity('assert', [1, 2], count($args), $e);
        }
        $cond = $this->expr($args[0]->value);
        $desc = isset($args[1]) ? $this->expr($args[1]->value) : $this->strConst('assert(' . AstExport::expr($args[0]->value) . ')');
        return "(phpn_assertions > 0 ? phpn_assert($cond, $desc) : phpn_bool(true))";
    }

    /** " in <file> on line <n>" of a call, for "Too few arguments to function f(), 0 passed in ... and ..." */
    private function passedIn(A\Node $call): string
    {
        return ' in ' . ($this->files[$call->fileIdx] ?? $this->file) . ' on line ' . ($call->line ?: $this->curLine);
    }

    private function checkArity(string $name, array $meta, int $n, A\Node $node): void
    {
        [$min, $max] = $meta;
        if ($n < $min) {
            $this->error("$name() expects " . ($min === $max ? 'exactly' : 'at least') . " $min argument" . ($min === 1 ? '' : 's') . ", $n given", $node);
        }
        if ($max >= 0 && $n > $max) {
            $this->error("$name() expects " . ($min === $max ? 'exactly' : 'at most') . " $max argument" . ($max === 1 ? '' : 's') . ", $n given", $node);
        }
    }

    /**
     * Named arguments to a built-in function: put in positional order by the signature of the same function in the PHP
     * that runs the compiler (reflection); skipped optional parameters get PHP's default values.
     * @param A\Arg[] $args
     * @return A\Arg[]
     */
    private function builtinNamedArgs(string $name, array $args, A\Node $node): array
    {
        $named = false;
        foreach ($args as $a) {
            $named = $named || $a->name !== null;
        }
        if (!$named) {
            return $args;
        }
        try {
            $params = (new \ReflectionFunction(function_exists($name) ? $name : (self::newerBuiltinStub($name) ?? $name)))->getParameters();
        } catch (\ReflectionException) {
            $this->error("Named arguments are not supported for built-in function $name()", $node);
        }
        $byName = [];
        foreach ($params as $i => $p) {
            $byName[$p->getName()] = $i;
        }
        $out = [];
        $seenNamed = false;
        foreach ($args as $a) {
            if ($a->name === null) {
                if ($seenNamed) {
                    $this->error('Cannot use positional argument after named argument', $a);
                }
                $out[count($out)] = $a;
                continue;
            }
            $seenNamed = true;
            if (isset($byName[$a->name]) && $params[$byName[$a->name]]->isVariadic() || !isset($byName[$a->name]) && $params && end($params)->isVariadic()) {
                $this->error("Internal function $name() does not accept named variadic arguments", $a);
            }
            if (!isset($byName[$a->name])) {
                $this->error("Unknown named parameter \${$a->name}", $a);
            }
            $i = $byName[$a->name];
            if (isset($out[$i])) {
                $this->error("Named parameter \${$a->name} overwrites previous argument", $a);
            }
            $out[$i] = new A\Arg($a->value);
            $out[$i]->line = $a->line;
            $out[$i]->fileIdx = $a->fileIdx;
        }
        for ($i = 0, $max = max(array_keys($out)); $i <= $max; $i++) {
            if (isset($out[$i])) {
                continue;
            }
            $p = $params[$i];
            $v = $p->isDefaultValueAvailable() ? $p->getDefaultValue() : null;
            $lit = match (true) {
                !$p->isDefaultValueAvailable() => null,
                is_int($v) => new A\IntLit($v),
                is_float($v) => new A\FloatLit($v),
                is_string($v) => new A\StrLit($v),
                is_bool($v) => new A\BoolLit($v),
                $v === null => new A\NullLit(),
                $v === [] => new A\ArrayLit([]),
                default => null,
            };
            if ($lit === null) {
                $this->error("$name(): Argument #" . ($i + 1) . " (\${$p->getName()}) not passed", $node);
            }
            $out[$i] = new A\Arg($lit);
        }
        ksort($out);
        return array_values($out);
    }

    /** the signature of a built-in function newer than the PHP that runs the compiler (for named arguments) */
    private static function newerBuiltinStub(string $name): ?\Closure
    {
        return match ($name) {
            'clamp' => static fn (mixed $value, mixed $min, mixed $max) => null,
            'array_first', 'array_last' => static fn (array $array) => null,
            'mb_trim', 'mb_ltrim', 'mb_rtrim' => static fn (string $string, ?string $characters = null, ?string $encoding = null) => null,
            'mb_ucfirst', 'mb_lcfirst' => static fn (string $string, ?string $encoding = null) => null,
            'array_find', 'array_find_key', 'array_any', 'array_all' => static fn (array $array, callable $callback) => null,
            default => null,
        };
    }

    /** @var array<string, array<int, array{string, string}>> builtin => position => [type, parameter name] */
    private array $builtinArgTypes = [];

    /**
     * The arguments of a built-in function call, those whose parameter PHP declares with a scalar or array type
     * (int, ?string, array|string, ...) wrapped in a check: PHP's coercion and its TypeError / null deprecation. The
     * signature is that of the same function in the PHP that runs the compiler (reflection). Only the program's own
     * code: package code and phpn's library keep calling the built-ins unchecked.
     */
    private function checkedBuiltinArgs(string $name, A\Call $e): A\Call
    {
        // hash_equals(): its parameters are declared string, but it rejects any other type itself (TypeError)
        if (isset($this->lenientFiles[$e->fileIdx]) || !function_exists($name) || str_starts_with($name, '__')
            || $name === 'hash_equals') {
            return $e;
        }
        $file = (string)($this->files[$e->fileIdx] ?? '');
        $root = dirname(__DIR__, 2);
        if (str_starts_with($file, "$root/lib/") || str_starts_with($file, "$root/src/")) {
            return $e;
        }
        if (!isset($this->builtinArgTypes[$name])) {
            $types = [];
            foreach ((new \ReflectionFunction($name))->getParameters() as $i => $p) {
                $t = $p->getType();
                if ($t === null || $p->isVariadic() || $p->isPassedByReference()) {
                    continue;
                }
                $ts = (string)$t;
                if (!preg_match('/^\??(int|float|string|bool|array|null)(\|(int|float|string|bool|array|null))*$/', $ts)
                    && $ts !== 'callable' && $ts !== '?callable') {
                    continue;
                }
                $types[$i] = [$ts, $p->getName()];
            }
            if ($name === 'round') {
                // the PHP running the compiler may predate the RoundingMode|int mode of PHP 8.4: only $num is checked
                $types = array_intersect_key($types, [0 => true]);
            }
            $this->builtinArgTypes[$name] = $types;
        }
        $types = $this->builtinArgTypes[$name];
        if (!$types) {
            return $e;
        }
        $args = $e->args;
        foreach ($args as $i => $arg) {
            if ($arg->unpack || $arg->name !== null) {
                return $e;
            }
            if (!isset($types[$i])) {
                continue;
            }
            [$ts, $pname] = $types[$i];
            $v = $arg->value;
            $lit = match (true) {
                $v instanceof A\IntLit => 'int', $v instanceof A\FloatLit => 'float', $v instanceof A\StrLit, $v instanceof A\Interp => 'string',
                $v instanceof A\BoolLit => 'bool', $v instanceof A\NullLit => 'null', $v instanceof A\ArrayLit => 'array', default => null,
            };
            if ($lit !== null && in_array($lit, explode('|', ltrim($ts, '?')), true)) {
                continue; // a literal of the right type
            }
            if (str_ends_with($ts, 'callable') && ($v instanceof A\Closure || $v instanceof A\FirstClassCallable
                || ($v instanceof A\NullLit && $ts[0] === '?'))) {
                continue;
            }
            $w = new A\BuiltinArg($v, $ts, $name, $i + 1, $pname);
            $w->line = $v->line ?: $e->line;
            $w->fileIdx = $e->fileIdx;
            $na = clone $arg;
            $na->value = $w;
            $args[$i] = $na;
        }
        if ($args === $e->args) {
            return $e;
        }
        $e = clone $e;
        $e->args = $args;
        return $e;
    }

    private function builtinCall(string $name, A\Call $e): string
    {
        if (($args = $this->builtinNamedArgs($name, $e->args, $e)) !== $e->args) {
            $e = clone $e;
            $e->args = $args;
        }
        if ($name === '__fn_params' || $name === '__closure_uses') {
            $this->usesFnParams = true;
        }
        if (in_array($name, ['var_dump', 'print_r', 'var_export'], true) && !$this->isLibFile($e->fileIdx)) {
            $this->dumpsClosures = true; // a Closure shows its name, file, line, variables and parameters
        }
        $countPos = ['preg_replace' => 4, 'preg_replace_callback' => 4, 'preg_replace_callback_array' => 3][$name] ?? null;
        // (a null $count is its default, filled in for a later named argument such as flags:)
        if ($countPos !== null && isset($e->args[$countPos]) && !$e->args[$countPos]->unpack
            && !$e->args[$countPos]->value instanceof A\NullLit) {
            // the by-reference $count: passed as null, then the count the runtime recorded is assigned
            $target = $e->args[$countPos]->value;
            $call = clone $e;
            $call->args[$countPos] = new A\Arg(new A\NullLit());
            if (!self::isWritable($target)) {
                $this->error("$name(): Argument #" . ($countPos + 1) . ' ($count) could not be passed by reference', $e);
            }
            $count = new A\Call('__preg_count', []);
            $count->line = $e->line;
            $assign = new A\Assign($target, $count);
            $assign->line = $e->line;
            $r = $this->tmp();
            return "({ Value $r = " . $this->builtinCall($name, $call) . '; ' . $this->expr($assign) . "; $r; })";
        }
        $e = $this->checkedBuiltinArgs($name, $e);
        $a = $this->callArgs($e->args);
        if ($a['n'] !== null) {
            $this->checkArity($name, $this->builtinMeta($name), $a['n'], $e);
            if (($fi = $this->builtinFrameInfo($name)) !== null) {
                [$ac, $av] = [$this->tmp(), $this->tmp()];
                return "({ {$a['pre']}int $ac = {$a['argc']}; Value *$av = {$a['argv']}; PHPN_BUILTIN_FRAME(&$fi, $ac, $av); phpn_b_$name(NULL, $ac, $av); })";
            }
            return $this->trackedBuiltin($name, "phpn_b_$name", 'NULL', $a['pre'], $a['argc'], $a['argv'], $e->fileIdx);
        }
        [$min, $max] = $this->builtinMeta($name);
        $t = $this->tmp();
        if (($fi = $this->builtinFrameInfo($name)) !== null) {
            $av = $this->tmp();
            return "({ {$a['pre']}int $t = {$a['argc']}; Value *$av = {$a['argv']}; phpn_bargc_check(\"$name\", $t, $min, $max); "
                . "PHPN_BUILTIN_FRAME(&$fi, $t, $av); phpn_b_$name(NULL, $t, $av); })";
        }
        return $this->trackedBuiltin($name, "phpn_b_$name", 'NULL', "{$a['pre']}int $t = {$a['argc']}; phpn_bargc_check(\"$name\", $t, $min, $max); ",
            $t, $a['argv'], $e->fileIdx);
    }

    /**
     * The call of a builtin from the program's code, with the builtin recorded while it runs (phpn_cur_builtin): a
     * fatal error inside it (the memory limit, ...) shows it as the innermost frame of the stack trace, as PHP does.
     * The arguments are evaluated first (a builtin called in them records itself and clears the record).
     */
    private function trackedBuiltin(string $name, string $fn, string $first, string $pre, string $argc, string $argv, int $fileIdx): string
    {
        if ($this->isLibFile($fileIdx)) {
            return self::wrap($pre, "$fn($first, $argc, $argv)");
        }
        [$ac, $av, $r] = [$this->tmp(), $this->tmp(), $this->tmp()];
        $args = $this->traceArgs ? " phpn_cur_builtin_argv = $av; phpn_cur_builtin_argc = $ac;" : '';
        return "({ {$pre}int $ac = $argc; Value *$av = $argv; phpn_cur_builtin = \"$name\"; phpn_cur_builtin_depth = phpn_depth;$args "
            . "Value $r = $fn($first, $ac, $av); phpn_cur_builtin = NULL; $r; })";
    }

    private function refBuiltinCall(string $name, A\Call $e): string
    {
        if (($args = $this->builtinNamedArgs($name, $e->args, $e)) !== $e->args) {
            $e = clone $e;
            $e->args = $args;
        }
        $e = $this->checkedBuiltinArgs($name, $e);
        $meta = Builtins::REF_FUNCS[$name];
        $hasSpread = false;
        foreach ($e->args as $i => $arg) {
            if ($arg->unpack && $i <= ($meta[2] ?? 0) && ($meta[2] ?? 0) !== -1) {
                $this->error("Argument unpacking is not supported for the by-reference argument of $name()", $arg);
            }
            $hasSpread = $hasSpread || $arg->unpack;
        }
        if (!$hasSpread) {
            $this->checkArity($name, $meta, count($e->args), $e);
        }
        $refPos = $meta[2] ?? 0;
        if ($refPos === -1) {
            // prefer-ref (sscanf, array_multisort): writable arguments go as T_REF, the others by value
            $a = $this->callArgs($e->args, [], array_fill(0, count($e->args), true));
            if (($fi = $this->builtinFrameInfo($name)) !== null) {
                [$ac, $av] = [$this->tmp(), $this->tmp()];
                return "({ {$a['pre']}int $ac = {$a['argc']}; Value *$av = {$a['argv']}; PHPN_BUILTIN_FRAME(&$fi, $ac, $av); phpn_br_$name(NULL, $ac, $av); })";
            }
            return $this->trackedBuiltin($name, "phpn_br_$name", 'NULL', $a['pre'], $a['argc'], $a['argv'], $e->fileIdx);
        }
        $p = $this->tmp();
        // when the by-reference argument is omitted (e.g. preg_match($p, $s)); preg_match*() take NULL and then
        // skip building the match arrays
        $ptr = in_array($name, ['preg_match', 'preg_match_all'], true) ? 'NULL' : '(Value[]){PHPN_NULL}';
        if (isset($e->args[$refPos])) {
            $refArg = $e->args[$refPos]->value;
            $isCall = $refArg instanceof A\Call || $refArg instanceof A\CallValue || $refArg instanceof A\MethodCall
                || $refArg instanceof A\StaticCall;
            if (!self::isWritable($refArg) && $isCall) {
                // end(explode(...)): PHP only notices "Only variables should be passed by reference" — use a temporary
                $val = $this->expr($refArg);
                if (!isset($this->lenientFiles[$e->fileIdx])) {
                    $ln = $e->line && !$this->isInternalFile($e->fileIdx) ? 'phpn_line = ' . self::loc($e->fileIdx, $e->line) . ', ' : '';
                    $val = "({ Value _bn = $val; {$ln}phpn_byref_notice(_bn); })";
                }
                $ptr = '(Value[]){' . $val . '}';
            } elseif (!self::isWritable($refArg)) {
                if (isset($this->lenientFiles[$e->fileIdx]) || !function_exists($name)) {
                    $this->error("$name(): Argument #" . ($refPos + 1) . ' could not be passed by reference', $e);
                }
                // a literal: PHP throws an Error when the call runs
                $pname = (new \ReflectionFunction($name))->getParameters()[$refPos]->getName();
                $msg = "$name(): Argument #" . ($refPos + 1) . " (\$$pname) could not be passed by reference";
                $ptr = '(phpn_throwf(&cls_Error, "%s", ' . $this->cStr($msg) . '), (Value[]){PHPN_NULL})';
            } else {
                $ptr = $this->lvalPtr($refArg, false, 3);
            }
        }
        $rest = $e->args;
        array_splice($rest, $refPos, 1);
        $a = $this->callArgs($rest);
        if (($fi = $this->builtinFrameInfo($name)) !== null) {
            [$ac, $av] = [$this->tmp(), $this->tmp()];
            // the frame's arguments: the by-reference one at its place (only when they can be shown)
            $targs = $this->traceArgs ? "phpn_argv_insert($ac, $av, $refPos, $p)" : $av;
            return "({ {$a['pre']}Value *$p = $ptr; int $ac = {$a['argc']}; Value *$av = {$a['argv']}; "
                . "PHPN_BUILTIN_FRAME(&$fi, $ac + " . ($this->traceArgs ? 1 : 0) . ", $targs); phpn_br_$name($p, $ac, $av); })";
        }
        return $this->trackedBuiltin($name, "phpn_br_$name", $p, "{$a['pre']}Value *$p = $ptr; ", $a['argc'], $a['argv'], $e->fileIdx);
    }

    private function userCall(A\FunctionDecl $fn, A\Call $e): string
    {
        if (array_filter($e->args, fn ($a) => $a->unpack) && array_filter($e->args, fn ($a) => $a->name !== null)
            && !array_filter($fn->params, fn ($p) => $p->byRef)) {
            // f(...$args, name: $v): bound when the call runs (the unpacked arguments are not known before)
            $dyn = new A\CallValue(new A\StrLit($fn->name), $e->args);
            $dyn->line = $e->line;
            $dyn->fileIdx = $e->fileIdx;
            return $this->expr($dyn);
        }
        if (self::isArgvFunction($fn)) {
            $args = $this->bindNamedArgs($e->args, $fn->params, $fn->name, $e, false);
            $a = $this->callArgs($args, [], self::paramRefPos($fn->params));
            return self::wrap($a['pre'], $this->fnCName(strtolower($fn->name)) . "({$a['argc']}, {$a['argv']})");
        }
        $args = $this->bindNamedArgs($e->args, $fn->params, $fn->name, $e, true);
        $n = count($args);
        $required = 0;
        foreach ($fn->params as $i => $p) {
            if ($p->default === null && !$p->variadic) {
                $required = $i + 1;
            }
        }
        $extraArgs = $n > count($fn->params) && !array_filter($fn->params, fn ($p) => $p->variadic || $p->byRef)
            && array_filter(array_slice($args, count($fn->params)), fn ($a) => !self::isLiteral($a->value));
        if ((($n < $required && $this->lateErrors) || $extraArgs) && !self::isArgvFunction($fn)) {
            // a call by name: the function's wrapper throws "Too few arguments" (in the function, on its line), as PHP
            // does; arguments beyond the parameters are evaluated (and dropped) there too
            $dyn = new A\CallValue(new A\StrLit($fn->name), $e->args);
            $dyn->line = $e->line;
            $dyn->fileIdx = $e->fileIdx;
            return $this->expr($dyn);
        }
        if ($n < $required) {
            $this->error("Too few arguments to function {$fn->name}(), $n passed" . $this->passedIn($e) . ' and ' .
                ($required === count($fn->params) ? 'exactly' : 'at least') . " $required expected", $e);
        }
        $exprs = [];
        $cvals = [];
        $refs = [];
        $variadicPos = null;
        foreach ($fn->params as $i => $p) {
            if ($p->variadic) {
                $variadicPos = $i;
                break;
            }
            if ($i < $n) {
                $a = $args[$i]->value;
                if ($p->byRef) {
                    if (!self::isWritable($a)) {
                        $this->error("{$fn->name}(): Argument #" . ($i + 1) . " (\${$p->name}) could not be passed by reference", $e);
                    }
                    $refs[$i] = $a;
                    continue;
                }
                $exprs[$i] = $a;
                $cvals[$i] = $this->copyExpr($a);
            }
        }
        $extra = [];
        if ($variadicPos !== null) {
            for ($i = $variadicPos; $i < $n; $i++) {
                $extra[] = $args[$i]->value;
            }
        }
        // evaluate left to right
        $allExprs = array_values($exprs);
        foreach ($extra as $x) {
            $allExprs[] = $x;
        }
        $allC = array_values($cvals);
        foreach ($extra as $x) {
            $allC[] = $this->copyExpr($x);
        }
        [$pre, $ordered] = $this->ordered($allExprs, $allC);
        $k = 0;
        foreach (array_keys($exprs) as $i) {
            $cvals[$i] = $ordered[$k++];
        }
        $extraC = array_slice($ordered, $k);

        $final = [];
        // a generator keeps its by-reference arguments: array elements become references (boxes), defaults get a box
        $gen = isset($this->genRefParams[strtolower(ltrim($fn->name, '\\'))]);
        foreach ($fn->params as $i => $p) {
            if ($p->variadic) {
                $t = $this->tmp();
                $arr = "({ Value $t = phpn_arr(" . max(1, count($extraC)) . '); ';
                foreach ($extraC as $x) {
                    $arr .= "phpn_variadic_push(&$t, $x); ";
                }
                $final[] = $arr . "$t; })";
                break;
            }
            if (isset($refs[$i])) {
                $r = $refs[$i];
                // a property or a static property becomes a reference (a typed property keeps checking the writes)
                $final[] = ($r instanceof A\PropFetch && !$r->nullsafe) || $r instanceof A\StaticPropFetch || ($gen && $r instanceof A\Index)
                    ? $this->refSourcePtr($r, $r) : $this->lvalPtr($r, false, 3);
            } elseif (isset($cvals[$i])) {
                $final[] = $cvals[$i];
            } elseif ($p->byRef) {
                $dv = $p->default !== null ? $this->constExpr($p->default) : 'PHPN_NULL';
                $final[] = $gen ? "phpn_retref_box($dv)" : '(Value[]){' . $dv . '}';
            } else {
                $final[] = $this->constExpr($p->default);
            }
        }
        return self::wrap($pre, $this->fnCName(strtolower($fn->name)) . '(' . implode(', ', $final) . ')');
    }

    private function callValue(A\CallValue $e): string
    {
        $spread = false;
        $named = [];
        foreach ($e->args as $arg) {
            $spread = $spread || $arg->unpack;
            if ($arg->name !== null) {
                $named[] = new A\ArrayItem(new A\StrLit($arg->name), $arg->value);
            } elseif ($named !== []) {
                $this->error($arg->unpack ? 'Cannot use argument unpacking after named arguments' : 'Cannot use positional argument after named argument', $arg);
            }
        }
        if ($named !== []) {
            // $f(a: 1): the named arguments are bound when the call runs, as `$f(...['a' => 1])` is
            $e = clone $e;
            $e->args = array_values(array_filter($e->args, fn ($a) => $a->name === null));
            $e->args[] = new A\Arg(new A\ArrayLit($named), true);
            $spread = true;
        }
        if ($spread) {
            $this->usesFnParams = true; // string keys of an unpacked array bind parameters by name (phpn_fn_infos)
        }
        // by-reference parameters of generator closures: 'g' (callArgs() makes an array element a reference)
        $a = $this->callArgs($e->args, [$e->callee], array_replace($this->closureRefPos, array_fill_keys(array_keys($this->genClosureRefPos), 'g')), $spread);
        $fn = $spread ? 'phpn_call_value_spread' : 'phpn_call_value';
        return self::wrap($a['pre'], "$fn({$a['lead'][0]}, {$a['argc']}, {$a['argv']})");
    }

    private function closure(A\Closure $c): string
    {
        return $this->withTypeRetry('closure' . ($this->closureN + 1), fn () => $this->closureImpl($c));
    }

    private function closureImpl(A\Closure $c): string
    {
        if ($c->byRefReturn) {
            self::markRefReturns($c->body);
        }
        $id = ++$this->closureN;
        $cname = "cl_$id";
        // PHP 8.4: {closure:<enclosing closure | function() | Class::method() | file>:<line>}
        $where = $this->scope->closureName ?? $this->scope->where ?? ($this->files[$c->fileIdx] ?? $this->file);
        $clName = '{closure:' . $where . ':' . $c->line . '}';
        $this->fnParams[$cname] = [$clName, $c->params];
        $this->fnKeyOf[$cname] = "closure$id";
        $this->fnWhere[$cname] = [(string)($this->files[$c->fileIdx] ?? $this->file), $c->line];
        $captures = $this->closureCaptures($c);
        $paramNames = array_map(fn (A\Param $p) => $p->name, $c->params);
        if ($c->isArrow) {
            $captures = array_values(array_filter($captures, fn ($n) => !in_array($n, $paramNames, true)));
        }

        // capture values from the outer scope (as of closure creation)
        if (in_array('this', $captures, true)) {
            $this->error('Cannot use $this as lexical variable', $c);
        }
        $seenUses = [];
        foreach ($c->uses as $u) {
            if (in_array($u->name, ['GLOBALS', '_SERVER', '_GET', '_POST', '_COOKIE', '_FILES', '_ENV', '_REQUEST', '_SESSION'], true)) {
                $this->error('Cannot use auto-global as lexical variable', $c);
            }
            if (isset($seenUses[$u->name])) {
                $this->error("Cannot use variable \$$u->name twice", $c);
            }
            $seenUses[$u->name] = true;
        }
        $byRefUses = [];
        foreach ($c->uses as $u) {
            if ($u->byRef) {
                $byRefUses[$u->name] = true;
            }
        }
        $this->closureByRef = $byRefUses;
        $this->fnUses[$cname] = array_map(fn ($n) => (isset($byRefUses[$n]) ? '&' : '') . $n, $captures);
        // use (&$x): pointer to the outer box (as an int; the conservative GC sees it)
        $capC = array_map(fn ($n) => isset($byRefUses[$n])
            ? 'phpn_int((int64_t)(intptr_t)phpn_ref_src(' . $this->var($n, 'ptr') . '))'
            : 'phpn_copy(' . $this->var($n) . ')', $captures);
        $outer = $this->scope;
        $bindThis = $outer->thisC !== null && !$c->isStatic;
        if ($outer->cls !== null) {
            $create = "phpn_closure_bound($cname, " . ($bindThis ? $outer->thisC : 'PHPN_NULL') . ', ' . ($outer->scopeExprC ?? "&{$outer->cls->cname}") . ', '
                . ($outer->calledC ?? 'NULL') . ', ' . count($captures) . ', ' . $this->valueArray($capC) . ')';
        } elseif ($outer->dynScope) {
            // inside a closure created outside a class: inherits its $this and class scope once that one is bound
            $create = "phpn_closure_bound($cname, " . ($bindThis ? 'self_->this_' : 'PHPN_NULL') . ', self_->scope, self_->called, '
                . count($captures) . ', ' . $this->valueArray($capC) . ')';
        } elseif ($outer->thisC === 'phpn_scope_this(sc)') {
            // in a dynamically included file: bound to the includer's $this (when it has one) and class scope, as PHP
            // does for a closure in a method; the body finds them through the closure (dynScope below)
            $this_ = $bindThis ? '(sc->self.t == T_OBJECT ? sc->self : PHPN_NULL)' : 'PHPN_NULL';
            $create = "phpn_closure_bound($cname, $this_, sc->cls, sc->cls, " . count($captures) . ', ' . $this->valueArray($capC) . ')';
        } else {
            $create = "phpn_closure_new($cname, " . $this->cStr($clName) . ', ' . count($captures) . ', ' . $this->valueArray($capC) . ')';
        }

        // generate the closure body as a separate C function
        $saved = [$this->scope, $this->out, $this->indent, $this->loops, $this->tryStack, $this->includeStack, $this->liveTemps];
        $this->liveTemps = [];
        $this->scope = new Scope('closure', "closure$id");
        $this->scope->closureName = $clName;
        $this->scope->cls = $outer->cls;
        $this->scope->thisC = $bindThis ? 'self_->this_' : null;
        $this->scope->calledC = $outer->calledC !== null ? 'self_->called' : null;
        if ($outer->cls !== null) {
            $this->scope->scopeExprC = 'self_->scope'; // Closure::bind($fn, $obj, Other::class) changes it
        }
        if ($outer->cls === null && !$c->isStatic) {
            // outside a class: $this and the class scope are those it gets from bindTo() / Closure::bind() / call()
            $this->scope->thisC = 'phpn_closure_this(self_)';
            $this->scope->dynScope = true;
        }
        $this->tryStack = [];
        $this->includeStack = [];
        $this->loops = [];
        $this->out = [];
        $this->indent = 1;
        $this->emit('(void)self_;');
        $this->emitFrame($clName, $outer->cls?->name(), $bindThis ? '->' : '::',
            $bindThis ? '(self_->this_.t == T_OBJECT ? self_->this_.o : NULL)' : null, true, $c->params);
        $errName = $outer->cls !== null ? $outer->cls->name() . '::' . $clName : $clName; // "C::{closure:...}(): Argument #1 ..."
        [$checks, $args] = $this->dynamicParams($errName, $c->params, false, decl: $c);
        foreach (explode("\n", rtrim($checks)) as $line) {
            $this->out[] = $line;
        }
        foreach ($c->params as $i => $p) {
            if ($p->byRef && !$p->variadic) {
                $this->emit('Value *' . $this->bindRefParam($p->name) . " = {$args[$i]};");
            } else {
                $this->emit('Value ' . $this->bindLocal($p->name) . " = {$args[$i]};");
            }
        }
        $this->emitVariadicRefWriteback($c->params);
        $this->scope->argvParams = $c->params;
        $this->emitParamChecks($c->params, $errName, $c);
        $this->setReturnType($c->returnType, $errName, $c);
        $closureBody = $c->isArrow ? [new A\Return_($c->arrowExpr)] : $c->body;
        if ($c->isArrow && $c->byRefReturn) {
            $closureBody[0]->byRef = true; // fn&($x) => $x
            $closureBody[0]->line = $c->arrowExpr->line ?: $c->line;
            $closureBody[0]->fileIdx = $c->arrowExpr->fileIdx;
        }
        if (!$this->lazyObjects && !self::containsYield($closureBody)) {
            // class-typed parameters the body never rebinds: property slots and calls bound at compile time, as in
            // methods, while the closure keeps the class scope it was compiled in
            $this->scope->paramClasses = $this->stableParamClasses($c->params, $closureBody);
            $this->scope->paramGuard = 'self_->scope == ' . ($outer->cls !== null ? '&' . $outer->cls->cname : 'NULL');
        }
        if (self::containsYield($closureBody)) {
            foreach ($c->params as $p) {
                if ($p->byRef && $p->variadic) {
                    $this->error('Variadic by-reference parameters in generator closures are not supported yet', $p);
                }
            }
            $gb = "gbc_$id";
            // a by-reference parameter: the generator keeps a reference to the caller's storage (phpn_gen_refarg)
            $vals = array_map(fn ($p) => $p->byRef ? 'phpn_gen_refarg(' . $this->var($p->name, 'ptr') . ')' : $this->var($p->name), $c->params);
            $new = $this->genFin("phpn_gen_new($gb, " . count($vals) . ', ' . $this->valueArray($vals) . ', self_->this_, self_->called, self_)', $closureBody);
            $this->emit('return ' . ($c->byRefReturn ? "phpn_gen_by_ref($new)" : $new) . ';');
            $sig = "static Value $cname(PClosure *self_, int argc, Value *argv)";
            $this->protos[] = "$sig;";
            $this->defs[] = "$sig {\n" . implode("\n", $this->out) . "\n}\n";
            $cls = $outer->cls;
            [$this->scope, $this->out, $this->indent, $this->loops, $this->tryStack, $this->includeStack, $this->liveTemps] = $saved;
            $this->genGeneratorBody($gb, $c->params, $closureBody, $cls, $bindThis, $outer->calledC !== null, $captures, $clName, null, $clName,
                $c->byRefReturn);
            return $create;
        }
        foreach ($captures as $i => $name) {
            if (in_array($name, $paramNames, true)) {
                $this->error("Cannot use lexical variable \$$name as a parameter name", $c);
            }
            if (isset($byRefUses[$name])) {
                $this->emit('Value *' . $this->bindRefParam($name) . " = (Value *)(intptr_t)self_->cap[$i].i;");
            } else {
                $this->emit('Value ' . $this->bindLocal($name) . " = phpn_copy(self_->cap[$i]);");
            }
        }
        if ($c->isArrow) {
            $this->inferTypes($c->params, $closureBody, "closure$id", $captures);
            $this->typedParamsAlias($c->params);
            if ($this->lineDirectives) {
                $this->emitLineDirective($c->arrowExpr->line ? $c->arrowExpr : $c);
            }
            $this->emit($this->stmtMark(self::loc($c->arrowExpr->fileIdx, $c->arrowExpr->line ?: $c->line)));
            if ($c->byRefReturn) {
                $this->genReturn($closureBody[0]); // fn&($x) => $x: the storage of $x
            } else {
                $this->emit('return ' . $this->checkReturn($this->copyExpr($c->arrowExpr), $c->arrowExpr) . ';');
            }
        } else {
            $locals = $this->bindFunctionScope($c->body, "closure$id", array_merge($paramNames, $captures));
            $this->inferTypes($c->params, $c->body, "closure$id", $captures);
            $this->typedParamsAlias($c->params);
            foreach ($locals as $lc) {
                $this->emit($this->declLine($lc));
            }
            $this->escapeIfTry($c->body, []);
            $this->stmts($c->body);
            $this->emit($this->implicitReturn());
        }
        $sig = "static Value $cname(PClosure *self_, int argc, Value *argv)";
        $this->protos[] = "$sig;";
        $this->defs[] = "$sig {\n" . implode("\n", $this->out) . "\n}\n";
        [$this->scope, $this->out, $this->indent, $this->loops, $this->tryStack, $this->includeStack, $this->liveTemps] = $saved;
        return $create;
    }

    private function match(A\Match_ $m): string
    {
        $s = $this->tmp();
        $r = $this->tmp();
        $code = "({ Value $s = " . $this->expr($m->subject) . "; Value $r; ";
        $default = null;
        $first = true;
        foreach ($m->arms as $arm) {
            if ($arm->conds === null) {
                if ($default !== null) {
                    $this->error('Match expressions may only contain one default arm', $arm);
                }
                $default = $arm;
                continue;
            }
            $conds = array_map(fn ($c) => "phpn_strict_eq($s, " . $this->expr($c) . ')', $arm->conds);
            $code .= ($first ? '' : 'else ') . 'if (' . implode(' || ', $conds) . ") $r = " . $this->expr($arm->body) . '; ';
            $first = false;
        }
        $fallback = $default !== null ? "$r = " . $this->expr($default->body) . ';' : "phpn_match_error($s);";
        $code .= $first ? "$fallback " : "else { $fallback } ";
        return $code . "$r; })";
    }

    /* ======================= assembly ======================= */

    /**
     * For the eval() interpreter: the parameters of every builtin in phpn_func_table, from PHP's own signatures
     * (ReflectionFunction, as for named arguments in compiled code): names, flags (by reference only for the builtins
     * phpn implements with by-reference arguments, Builtins::REF_FUNCS) and default values, encoded as
     * "n" null, "b0"/"b1", "i<int>", "f<float>", "s<string>", "a" empty array (NULL: none).
     * @return string[]
     */
    /**
     * A PParamInfo initializer. With Reflection or the eval() interpreter linked in, a default value is recorded after
     * the type (PARAM_DEFAULT, runtime/phpn.h) for ReflectionParameter::getDefaultValue().
     */
    private function paramInfoC(A\Param $p): string
    {
        $flags = ($p->default !== null ? 1 : 0) | ($p->variadic ? 2 : 0) | ($p->byRef ? 4 : 0);
        $type = $p->type !== null ? $this->cStr($p->type) : 'NULL';
        $def = $this->paramDefaultEnc($p);
        if ($def !== null) {
            $flags |= 8;
            $type = $this->cStr(($p->type ?? '') . "\0" . $def);
        }
        return '{' . $this->cStr($p->name) . ", $flags, $type}";
    }

    /** a parameter's default value encoded as runtime/phpn.h says, or null when it is not recorded */
    private function paramDefaultEnc(A\Param $p): ?string
    {
        if ($p->default === null || !array_intersect(['reflection', 'interp'], $this->modules)) {
            return null;
        }
        $d = $p->default;
        $neg = false;
        if ($d instanceof A\Unary && $d->op === '-' && ($d->expr instanceof A\IntLit || $d->expr instanceof A\FloatLit)) {
            $neg = true;
            $d = $d->expr;
        }
        $enc = match (true) {
            $d instanceof A\NullLit => 'n',
            $d instanceof A\BoolLit => 'b' . (int)$d->value,
            $d instanceof A\IntLit => 'i' . ($neg ? '-' : '') . $d->value,
            $d instanceof A\FloatLit => 'f' . ($neg ? '-' : '') . var_export($d->value, true),
            $d instanceof A\StrLit => 's' . $d->value,
            $d instanceof A\ArrayLit && !$d->items => 'a',
            $d instanceof A\ConstFetch && in_array(strtolower(ltrim($d->name, '\\')), ['null', 'true', 'false'], true)
                => ['null' => 'n', 'true' => 'b1', 'false' => 'b0'][strtolower(ltrim($d->name, '\\'))],
            $d instanceof A\ConstFetch && is_scalar($v = self::coreConstant($d->name)) => match (true) {
                is_int($v) => 'i' . $v,
                is_float($v) => 'f' . var_export($v, true),
                is_bool($v) => 'b' . (int)$v,
                default => 's' . $v,
            },
            default => 'u',
        };
        return $enc;
    }

    /** the value of a PHP core constant (PHP_INT_MAX, PHP_EOL, E_ALL ...), null for any other name */
    private static function coreConstant(string $name): mixed
    {
        static $core = null;
        $core ??= get_defined_constants(true)['Core'] ?? [];
        $n = ltrim($name, '\\');
        $p = strrpos($n, '\\');
        $n = $p === false ? $n : substr($n, $p + 1);
        return in_array($n, ['PHP_OS', 'PHP_OS_FAMILY', 'PHP_VERSION', 'PHP_BINARY', 'DIRECTORY_SEPARATOR', 'PATH_SEPARATOR', 'PHP_EOL'], true)
            ? null : ($core[$n] ?? null);
    }

    private function interpBuiltinTable(): array
    {
        $names = array_keys($this->allBuiltins());
        foreach (Builtins::ALIASES as $alias => $target) {
            if (isset(Builtins::FUNCS[$target])) {
                $names[] = $alias;
            }
        }
        foreach (Builtins::REF_FUNCS as $name => $_) {
            if (!isset($this->functions[$name])) {
                $names[] = $name;
            }
        }
        $defs = $rows = [];
        foreach (array_unique($names) as $i => $name) {
            if (!function_exists($name)) {
                continue;
            }
            $ref = isset(Builtins::REF_FUNCS[Builtins::resolve($name)]);
            $cells = $dcells = [];
            foreach ((new \ReflectionFunction($name))->getParameters() as $p) {
                $flags = ($p->isOptional() ? 1 : 0) | ($p->isVariadic() ? 2 : 0) | ($ref && $p->isPassedByReference() ? 4 : 0);
                $cells[] = '{' . $this->cStr($p->getName()) . ", $flags, NULL}";
                $d = 'NULL';
                if ($p->isDefaultValueAvailable()) {
                    $v = $p->getDefaultValue();
                    $enc = match (true) {
                        $v === null => 'n',
                        is_bool($v) => 'b' . (int)$v,
                        is_int($v) => "i$v",
                        is_float($v) => 'f' . var_export($v, true),
                        is_string($v) => "s$v",
                        $v === [] => 'a',
                        default => null,
                    };
                    $d = $enc !== null ? $this->cStr($enc) : 'NULL';
                }
                $dcells[] = $d;
            }
            if (!$cells) {
                continue;
            }
            $defs[] = "static const PParamInfo ibp_{$i}[] = {" . implode(', ', $cells) . '};';
            $defs[] = "static const char *const ibd_{$i}[] = {" . implode(', ', $dcells) . '};';
            $rows[] = '    {' . $this->cStr($name) . ", ibp_$i, ibd_$i, " . count($cells) . '},';
        }
        return array_merge($defs, ['const PInterpBuiltin phpn_interp_builtins[] = {'], $rows ?: ['    {NULL, NULL, NULL, 0},'],
            ['};', 'const int phpn_interp_builtins_len = ' . count($rows) . ';']);
    }

    /** @var array<string, string> builtin => its PFnInfo (builtinFrameInfo()) */
    private array $builtinFrames = [];
    /** @var ?string[] PFnInfo definitions made while assemble() writes the function table */
    private ?array $lateFrameDefs = null;

    /**
     * A builtin that calls back into PHP code (a callable parameter: array_map(), usort(), preg_replace_callback(), ...)
     * has a frame of its own while it runs, as an internal function has in PHP: a stack trace shows it, and the calls
     * it makes as "[internal function]". The name of its PFnInfo, or null for the other builtins.
     */
    private function builtinFrameInfo(string $name): ?string
    {
        if (isset($this->builtinFrames[$name])) {
            return $this->builtinFrames[$name];
        }
        if (in_array($name, ['call_user_func', 'call_user_func_array', 'forward_static_call', 'forward_static_call_array',
            'is_callable', 'func_get_args'], true) || str_starts_with($name, '__') || !function_exists($name)) {
            return null;
        }
        $calls = false;
        foreach ((new \ReflectionFunction($name))->getParameters() as $p) {
            $calls = $calls || str_contains((string)$p->getType(), 'callable');
        }
        if (!$calls) {
            return null;
        }
        $fi = 'fib_' . self::mangle($name);
        $def = "static const PFnInfo $fi = {" . $this->cStr($name) . ', NULL, NULL, 1};';
        if ($this->lateFrameDefs !== null) {
            $this->lateFrameDefs[] = $def; // assemble() has emitted the type definitions already
        } else {
            $this->typeDefs[] = $def;
        }
        return $this->builtinFrames[$name] = $fi;
    }

    /** @var array<string, true> builtins a first-class callable names (they get an fa_ wrapper, see byNameWrapper()) */
    private array $byNameWrapped = [];

    /**
     * The number of arguments PHP accepts for a builtin: from the PHP that runs the compiler when it has the
     * function (its signature is PHP's own), otherwise phpn's table. [min, max (-1: any)]
     */
    private function builtinArity(string $name, array $meta): array
    {
        if (!str_starts_with($name, '__') && function_exists($name)) {
            $rf = new \ReflectionFunction($name);
            return [$rf->getNumberOfRequiredParameters(), $rf->isVariadic() ? -1 : $rf->getNumberOfParameters()];
        }
        return [$meta[0], $meta[1]];
    }

    /**
     * fa_<name>: a builtin called by name ('strlen', strlen(...), a callback of array_map()...) checks the number of
     * arguments as PHP's parameter parsing does (ArgumentCountError); a direct call is checked when it is compiled
     */
    private function byNameWrapper(string $display, string $target, array $meta): string
    {
        [$min, $max] = $this->builtinArity($display, $meta);
        $cond = $max >= 0 ? ($min > 0 ? "argc < $min || argc > $max" : "argc > $max") : "argc < $min";
        $fi = $this->builtinFrameInfo($target);
        $frame = $fi !== null ? "    PHPN_BUILTIN_FRAME(&$fi, argc, argv);\n" : '';
        if (isset(Builtins::DEPRECATED[$display])) {
            [$since, $msg] = Builtins::DEPRECATED[$display];
            $frame .= '    phpn_error(8192, ' . $this->cStr("Function $display() is deprecated since $since" . ($msg !== '' ? ", $msg" : '')) . ");\n";
        }
        if ($min === 0 && $max < 0) {
            return "static Value fa_$display(PClosure *self_, int argc, Value *argv) {\n{$frame}    return phpn_b_$target(self_, argc, argv);\n}";
        }
        return "static Value fa_$display(PClosure *self_, int argc, Value *argv) {\n"
            . "    if (__builtin_expect($cond, 0)) phpn_builtin_argc_error(" . $this->cStr($display) . ", argc, $min, $max);\n"
            . $frame
            . "    return phpn_b_$target(self_, argc, argv);\n}";
    }

    /** C statements that set the ini settings the build starts with (Driver::$ini) */
    private function iniInit(): array
    {
        $out = [];
        if ($this->assertionsCompiled()) {
            $out[] = 'phpn_assertions = ' . (int)$this->ini['zend.assertions'] . ';';
        }
        if (isset($this->ini['zend.exception_ignore_args'])) {
            $out[] = 'phpn_exception_ignore_args = ' . (self::iniOn($this->ini['zend.exception_ignore_args']) ? 'true' : 'false') . ';';
        }
        foreach (['zend.exception_string_param_max_len' => 'phpn_exception_string_param_max_len', 'precision' => 'phpn_precision',
            'serialize_precision' => 'phpn_serialize_precision'] as $k => $c) {
            if (isset($this->ini[$k])) {
                $out[] = "$c = " . (int)$this->ini[$k] . ';';
            }
        }
        if (isset($this->ini['fiber.stack_size'])) {
            $out[] = 'phpn_fiber_stack_size = ' . self::iniBytes($this->ini['fiber.stack_size']) . ';';
        }
        if (isset($this->ini['fatal_error_backtraces'])) {
            $out[] = 'phpn_fatal_backtraces = ' . (self::iniOn($this->ini['fatal_error_backtraces']) ? 'true' : 'false') . ';';
        }
        return $out;
    }

    /** a size setting ("8M", "512K", "1G" or bytes) in bytes, as PHP reads it */
    private static function iniBytes(string $v): int
    {
        $n = (float)$v;
        $n *= match (strtolower(substr(rtrim($v), -1))) { 'k' => 1024, 'm' => 1024 ** 2, 'g' => 1024 ** 3, default => 1 };
        return max(0, (int)$n);
    }

    /** zend.assertions >= 0 at the start: assert() is compiled (and zend.assertions can switch it on and off) */
    private function assertionsCompiled(): bool
    {
        return (int)($this->ini['zend.assertions'] ?? -1) >= 0;
    }

    private function assemble(array $mainBody): string
    {
        $src = [];
        $src[] = '/* generated by phpn: ' . basename($this->file) . ' */';
        if ($this->programHasDestructor()) {
            $src[] = '#define PHPN_DTOR_PROGRAM 1 /* (PHPN_CLOBBER_SAVED() also clears the callee-saved vector registers) */';
        }
        $src[] = '#include "phpn.h"';
        $src[] = '#include <math.h>';
        $src[] = '#include <stdio.h>';
        $src[] = '';
        $src[] = '/* standard library */';
        foreach ($this->allBuiltins() as $name => $_) {
            $src[] = "PHPN_BUILTIN($name);";
        }
        foreach (Builtins::REF_FUNCS as $name => $_) {
            $src[] = "PHPN_BUILTIN_REF($name);";
        }
        // by-reference builtins called by name or as a first-class callable ('sort', array_walk(...)): the
        // by-reference argument is the caller's variable when it arrives as T_REF, otherwise a copy
        foreach (Builtins::REF_FUNCS as $name => $meta) {
            $rp = $meta[2] ?? 0;
            if ($rp === -1) {
                $src[] = "static Value fwr_$name(PClosure *self_, int argc, Value *argv) { (void)self_; return phpn_br_$name(NULL, argc, argv); }";
                continue;
            }
            [$min, $max] = $this->builtinArity($name, $meta);
            $src[] = "static Value fwr_$name(PClosure *self_, int argc, Value *argv) {\n"
                . "    (void)self_;\n"
                . "    if (__builtin_expect(argc < $min" . ($max >= 0 ? " || argc > $max" : '') . ', 0)) phpn_builtin_argc_error(' . $this->cStr($name) . ", argc, $min, $max);\n"
                . "    Value *ref = argc > $rp ? (argv[$rp].t == T_REF ? argv[$rp].p : &argv[$rp]) : (Value[]){PHPN_NULL};\n"
                . "    Value *rest = argc > 1 ? phpn_alloc(sizeof(Value) * argc) : NULL;\n"
                . "    int n = 0;\n"
                . "    for (int i = 0; i < argc; i++) if (i != $rp) rest[n++] = phpn_deref(argv[i]);\n"
                . "    return phpn_br_$name(ref, n, rest);\n"
                . '}';
        }
        $src[] = '';
        // these add string constants (K[...]), so they run before K is sized
        $this->genConstTable();
        $interp = in_array('interp', $this->modules, true);
        if ($interp) {
            $this->usesFnParams = true; // the interpreter passes by-reference and named arguments to compiled functions
        }
        $this->genFnInfos();
        $src[] = 'static Value K[' . max(1, count($this->strConsts)) . '];';
        $src[] = 'static Value CA[' . max(1, count($this->constArrays)) . ']; /* constant array literals */';
        $src[] = 'static uint64_t KH[' . max(1, count($this->strConsts)) . '];';
        foreach (array_keys($this->globals) as $g) {
            $src[] = 'static Value ' . (isset($this->boxedGlobals[$g]) ? '*' : '') . 'g_' . self::mangle((string)$g) . ';';
            if (isset($this->boxedGlobals[$g])) {
                $src[] = 'static Value *gh_' . self::mangle((string)$g) . '; /* the binding g_ holds (PBox::rc) */';
            }
        }
        foreach ($this->userConsts as $c) {
            $src[] = "static Value $c = {.t = T_UNDEF};";
        }
        foreach ($this->staticDecls as $d) {
            $src[] = $d;
        }
        $src[] = '';
        foreach ($this->protos as $p) {
            $src[] = $p;
        }
        $src[] = '';
        $src[] = '/* inline caches */';
        foreach ($this->cacheDecls as $d) {
            $src[] = $d;
        }
        $src[] = '';
        $src[] = '/* classes */';
        foreach ($this->classes as $c) {
            $src[] = "PClass {$c->cname};";
        }
        $src[] = 'extern PClass cls_Traversable;';
        $src[] = '/* types */';
        foreach ($this->typeDefs as $d) {
            $src[] = $d;
        }
        foreach ($this->classDefs as $d) {
            $src[] = $d;
        }
        $files = $this->files ?: [$this->file];
        if ($interp) {
            $files[] = "eval()'d code"; // phpn_line of interpreted code (runtime/mod_interp.c)
        }
        $src[] = 'const char *const phpn_files[] = {' . implode(', ', array_map(fn ($f) => $this->cStr($f), $files)) . '};';
        $strictRow = [];
        foreach ($files as $i => $_) {
            $strictRow[] = isset($this->strictFiles[$i]) ? 'true' : 'false';
        }
        $src[] = 'const bool phpn_files_strict[] = {' . implode(', ', $strictRow) . '};';
        $src[] = 'const PClassEntry phpn_class_table[] = {';
        foreach ($this->classes as $c) {
            $src[] = '    {' . $this->cStr($c->name()) . ", &{$c->cname}},";
        }
        $src[] = '};';
        $src[] = 'const int phpn_class_table_len = ' . count($this->classes) . ';';
        $src[] = '';
        $src[] = 'static Value phpn_builtin_const(const char *name, size_t len);';
        $src[] = 'static void phpn_consts_init(void) {';
        $src[] = '    phpn_builtin_const_fn = phpn_builtin_const;';
        foreach ($this->strConsts as $s => $i) {
            $s = (string)$s;
            $src[] = "    K[$i] = phpn_str(" . $this->cStr($s) . ', ' . strlen($s) . ');';
        }
        foreach ($this->keyHashes as $i => $_) {
            $src[] = "    KH[$i] = phpn_hash_str(K[$i].s->data, K[$i].len);";
        }
        $src[] = '}';
        $src[] = '';
        foreach ($this->defs as $d) {
            $src[] = $d;
        }
        $src[] = 'static void phpn_classes_init(void) {';
        foreach ($this->classInit as $l) {
            $src[] = $l;
        }
        $src[] = '}';
        $src[] = '';
        // (__destruct checks: a frame of its own, below main()'s, see phpn_main_top)
        $src[] = $this->programHasDestructor() ? '__attribute__((noinline)) static void phpn_main(void) {' : 'static void phpn_main(void) {';
        if ($this->programHasDestructor()) {
            $src[] = '    phpn_main_sp = PHPN_SP(); /* (__destruct checks: where the frame of a function main calls ends) */';
        }
        foreach ($mainBody as $l) {
            $src[] = $l;
        }
        $src[] = '}';
        $src[] = '';
        $tableAt = count($src);
        $this->lateFrameDefs = [];
        $src[] = 'const PFuncEntry phpn_func_table[] = {';
        $count = 0;
        foreach ($this->functions as $lc => $fn) {
            $src[] = '    {' . $this->cStr($lc) . ', fw_' . self::mangle($lc) . ', true},';
            $count++;
        }
        // builtins callable by name: all of them, or (the usual case) only those whose name the sources mention other
        // than in a direct call — the rest are left out so that the linker can drop their code (runtime/phpn.c lists
        // the names left out, for the error message of a call by a name built at run time)
        $byName = $interp ? null : $this->calledByName;
        if ($byName !== null) {
            foreach ($this->units as $u) {
                if ($u->evalCode !== null) {
                    $byName += self::namesUsedByName($u->evalCode);
                }
            }
        }
        $pruned = [];
        $keep = function (string $name) use ($byName, &$pruned): bool {
            if ($byName === null || isset($byName[$name])) {
                return true;
            }
            $pruned[] = $name;
            return false;
        };
        $wrappers = [];
        foreach ($this->allBuiltins() as $name => $meta) {
            if ($keep($name) || isset($this->byNameWrapped[$name])) {
                $wrappers[] = $this->byNameWrapper($name, $name, $meta);
            }
            if ($keep($name)) {
                $src[] = '    {' . $this->cStr($name) . ", fa_$name},";
                $count++;
            }
        }
        foreach (Builtins::ALIASES as $alias => $target) {
            if (isset(Builtins::FUNCS[$target]) && $keep($alias)) {
                $wrappers[] = $this->byNameWrapper($alias, $target, Builtins::FUNCS[$target]);
                $src[] = '    {' . $this->cStr($alias) . ", fa_$alias},";
                $count++;
            }
        }
        array_splice($src, $tableAt, 0, array_merge($this->lateFrameDefs, $wrappers));
        foreach (Builtins::REF_FUNCS as $name => $_) {
            if (!isset($this->functions[$name]) && $keep($name)) {
                $src[] = '    {' . $this->cStr($name) . ", fwr_$name, true},";
                $count++;
            }
        }
        if ($count === 0) {
            $src[] = '    {NULL, NULL, false},';
        }
        $src[] = '};';
        $src[] = "const int phpn_func_table_len = $count;";
        $src[] = 'const char *const phpn_func_pruned = ' . ($pruned ? $this->cStr(' ' . implode(' ', $pruned) . ' ') : 'NULL') . ';';
        $src[] = '';
        // dynamic include / eval(): the units by path and by code (runtime/stdlib.c)
        $inc = $ev = [];
        foreach ($this->units as $i => $u) {
            if ($u->evalCode === null) {
                $inc[] = '    {' . $this->cStr($u->path) . ", iu_$i, " . ($u->onceId !== null ? "&inc_once_{$u->onceId}" : 'NULL') . '},';
                continue;
            }
            [$skel, $names] = \Phpn\BuildHooks::evalSkeleton($u->evalCode);
            $namesC = $names ? '(const char *const[]){' . implode(', ', array_map(fn ($n) => $this->cStr($n), $names)) . '}' : 'NULL';
            $ev[] = '    {' . $this->cStr($u->evalCode) . ', ' . strlen($u->evalCode) . ", iu_$i, " . $this->cStr($skel) . ', '
                . strlen($skel) . ", $namesC, " . count($names) . '},';
        }
        $src[] = 'const PIncEntry phpn_inc_table[] = {';
        array_push($src, ...($inc ?: ['    {NULL, NULL, NULL},']));
        $src[] = '};';
        $src[] = 'const int phpn_inc_table_len = ' . count($inc) . ';';
        $src[] = 'const PEvalEntry phpn_eval_table[] = {';
        array_push($src, ...($ev ?: ['    {NULL, 0, NULL, NULL, 0, NULL, 0},']));
        $src[] = '};';
        $src[] = 'const int phpn_eval_table_len = ' . count($ev) . ';';
        $src[] = '';
        if ($interp) {
            // the eval() interpreter: parameters of the builtins (names, by-reference, defaults), the main script's
            // variables, its file index
            array_push($src, ...$this->interpBuiltinTable());
            $src[] = 'const PInterpGlobal phpn_interp_globals[] = {';
            foreach (array_keys($this->globals) as $g) {
                $gc = 'g_' . self::mangle((string)$g);
                $src[] = '    {' . $this->cStr((string)$g) . ', ' . (isset($this->boxedGlobals[$g]) ? "NULL, &$gc" : "&$gc, NULL") . '},';
            }
            if (!$this->globals) {
                $src[] = '    {NULL, NULL, NULL},';
            }
            $src[] = '};';
            $src[] = 'const int phpn_interp_globals_len = ' . count($this->globals) . ';';
            $src[] = 'const int phpn_interp_file = ' . (count($files) - 1) . ';';
            $src[] = '';
        }
        $src[] = 'static void phpn_register_roots(void) {';
        $src[] = '    phpn_gc_add_const_root(K, sizeof K);';
        $src[] = '    phpn_gc_add_const_root(CA, sizeof CA);';
        foreach (array_keys($this->globals) as $g) {
            // a global bound by reference (`global $x`, `&`) is a reference in PHP's symbol table: not released first
            $src[] = isset($this->boxedGlobals[$g]) ? '    phpn_gc_add_root(&g_' . self::mangle((string)$g) . ', sizeof(Value));'
                : '    phpn_gc_add_global(&g_' . self::mangle((string)$g) . ');';
        }
        foreach ($this->userConsts as $c) {
            $src[] = "    phpn_gc_add_root(&$c, sizeof(Value));";
        }
        foreach (array_unique($this->gcRoots) as $r) {
            $src[] = "    phpn_gc_add_root(&$r, sizeof(Value));";
        }
        $src[] = '}';
        $src[] = '';
        $src[] = '#ifdef PHPN_LIB';
        $src[] = 'int phpn_app_main(int argc, char **argv) {  /* Android: called via JNI */';
        $src[] = '#else';
        $src[] = 'int main(int argc, char **argv) {';
        $src[] = '#endif';
        $src[] = '    phpn_gc_stack_bottom_hint = __builtin_frame_address(0);';
        $src[] = '    phpn_init(argc, argv);';
        foreach ($this->iniInit() as $l) {
            $src[] = "    $l";
        }
        $src[] = '    phpn_register_roots();';
        $src[] = '    phpn_consts_init();';
        $src[] = '    phpn_file = ' . $this->cStr((string)(realpath($this->file) ?: $this->file)) . ';';
        $src[] = '    phpn_classes_init();';
        if ($interp) {
            $src[] = '    phpn_interp_init();';
        }
        if ($this->programHasDestructor()) {
            $src[] = '    phpn_main_top = PHPN_SP_NOW(); /* (__destruct checks: where the frame of phpn_main() ends) */';
        }
        if ($this->programHasDestructor() && $this->anyFinally && in_array('fiber', $this->modules, true)) {
            $src[] = '    phpn_fiber_fin = true; /* (a fiber dropped while suspended runs its pending finally blocks) */';
        }
        $src[] = '    phpn_main();';
        if ($this->programHasDestructor()) {
            $src[] = '    phpn_main_sp = NULL; /* (it returned) */';
        }
        $src[] = '    phpn_shutdown();';
        $src[] = '    return 0;';
        $src[] = '}';
        return implode("\n", $src) . "\n";
    }
}
