<?php

declare(strict_types=1);

namespace Phpn\Ast;

abstract class Node
{
    public int $line = 0;
    /** which file it came from (index into Driver::$files) */
    public int $fileIdx = 0;
    /** the attributes (#[...]) of a declaration, a closure or a parameter (kept for Reflection's getAttributes()) */
    public ?AttrList $attrList = null;
}

/**
 * The attribute groups of a declaration. Not a Node: passes that walk the AST do not see the arguments (they are
 * compiled on their own when a program reads them through Reflection, src/AttrLower.php)
 */
final class AttrList
{
    /** @param Attribute[][] $groups */
    public function __construct(public array $groups)
    {
    }

    /** @return Attribute[] */
    public function all(): array
    {
        return array_merge(...$this->groups);
    }
}

/** one attribute: #[Name(args)] */
final class Attribute extends Node
{
    /** @param Arg[] $args */
    public function __construct(public string $name, public array $args)
    {
    }
}

abstract class Expr extends Node
{
}

abstract class Stmt extends Node
{
}

/* ======================= expressions ======================= */

final class IntLit extends Expr { public function __construct(public int $value) {} }
final class FloatLit extends Expr { public function __construct(public float $value) {} }
final class StrLit extends Expr { public function __construct(public string $value) {} }
final class BoolLit extends Expr { public function __construct(public bool $value) {} }
final class NullLit extends Expr {}

/** "Hello $name!" — parts: StrLit or any Expr */
final class Interp extends Expr { /** @param Expr[] $parts */ public function __construct(public array $parts) {} }

final class Variable extends Expr { public function __construct(public string $name) {} }
/** $$name / ${expr}: a variable of the current scope chosen by name at run time */
final class VarVar extends Expr { public function __construct(public Expr $name) {} }

/** $a[key] or $a[] (key === null) */
final class Index extends Expr { public function __construct(public Expr $base, public ?Expr $key) {} }

final class ArrayItem extends Node
{
    public function __construct(public ?Expr $key, public Expr $value, public bool $unpack = false, public bool $byRef = false) {}
}

/** [..] or array(..); in destructuring, elements may be null */
final class ArrayLit extends Expr
{
    /** Foo::$name(): the callable [Foo::class, $name], whose name must be a string */
    public bool $methodName = false;

    /** @param (ArrayItem|null)[] $items */
    public function __construct(public array $items, public bool $isList = false) {}
}

/** $x = v, $x += v ($op = '+'), ... */
final class Assign extends Expr { public function __construct(public Expr $target, public Expr $value, public ?string $op = null) {} }

final class Binary extends Expr { public function __construct(public string $op, public Expr $left, public Expr $right) {} }
final class Unary extends Expr { public function __construct(public string $op, public Expr $expr) {} }
final class Cast extends Expr { public function __construct(public string $type, public Expr $expr) {} }
final class IncDec extends Expr { public function __construct(public Expr $target, public bool $inc, public bool $prefix) {} }
final class Ternary extends Expr { public function __construct(public Expr $cond, public ?Expr $then, public Expr $else) {} }

final class Arg extends Node { public function __construct(public Expr $value, public bool $unpack = false, public ?string $name = null) {} }

/** $a = &$b */
/** parameter skipped with named arguments: the callee uses the default value */
final class DefaultArg extends Expr {}

final class AssignRef extends Expr { public function __construct(public Expr $target, public Expr $source) {} }

/** strlen(...), $obj->m(...), Foo::bar(...) — first-class callable */
final class FirstClassCallable extends Expr { public function __construct(public Expr $call) {} }

/** call by name: foo(1, 2) */
final class Call extends Expr
{
    /** @param Arg[] $args @param ?string $fallback global name if not found in the namespace */
    public function __construct(public string $name, public array $args, public ?string $fallback = null) {}
}

/** call through a value: $f(1, 2) */
final class CallValue extends Expr
{
    /** a partial application (PHP 8.6) compiled as this call of a closure: the original call, with Placeholder arguments */
    public ?Expr $pfa = null;

    /** @param Arg[] $args */
    public function __construct(public Expr $callee, public array $args) {}
}

/** `?` / `...` argument of a partial function application; replaced by the parser (Parser::partial()) */
final class Placeholder extends Expr { public function __construct(public bool $variadic = false) {} }

final class ConstFetch extends Expr { public function __construct(public string $name, public ?string $fallback = null) {} }
final class Isset_ extends Expr { /** @param Expr[] $vars */ public function __construct(public array $vars) {} }
final class Empty_ extends Expr { public function __construct(public Expr $expr) {} }
final class Exit_ extends Expr { public function __construct(public ?Expr $expr) {} }
final class Print_ extends Expr { public function __construct(public Expr $expr) {} }

final class Param extends Node
{
    public function __construct(
        public string $name,
        public ?Expr $default = null,
        public bool $byRef = false,
        public bool $variadic = false,
        public ?string $type = null,
        public int $promote = 0,          // constructor property promotion: VIS_* (0 = none)
        public bool $promoteReadonly = false,
    ) {}

    /** promoted property: set visibility (VIS_*, 0 = same as $promote), `final`, property hooks ('get'/'set' => true) */
    public int $promoteSetVis = 0;
    public bool $promoteFinal = false;
    public array $hooks = [];
    /** #[\SensitiveParameter]: stack traces show the argument as a SensitiveParameterValue */
    public bool $sensitive = false;
    public bool $virtual = false;
}

final class ClosureUse extends Node { public function __construct(public string $name, public bool $byRef = false) {} }

final class Closure extends Expr
{
    public ?string $returnType = null;
    /** function &() */
    public bool $byRefReturn = false;
    /** for stack traces: the declaring namespace */
    public string $ns = '';
    /** a partial application (PHP 8.6) compiled as this closure: the original call, with Placeholder arguments */
    public ?Expr $pfa = null;

    /**
     * @param Param[] $params
     * @param ClosureUse[] $uses
     * @param Stmt[]|null $body
     */
    public function __construct(
        public array $params,
        public array $uses,
        public ?array $body,
        public ?Expr $arrowExpr,
        public bool $isArrow,
        public bool $isStatic = false,
    ) {}
}

final class MatchArm extends Node { /** @param Expr[]|null $conds null = default */ public function __construct(public ?array $conds, public Expr $body) {} }
final class Match_ extends Expr { /** @param MatchArm[] $arms */ public function __construct(public Expr $subject, public array $arms) {} }

/* ======================= statements ======================= */

final class Echo_ extends Stmt { /** @param Expr[] $exprs */ public function __construct(public array $exprs) {} }
final class ExprStmt extends Stmt
{
    /** (void) $expr; — the result is discarded on purpose (no #[\NoDiscard] warning) */
    public bool $voidCast = false;

    public function __construct(public Expr $expr) {}
}
final class InlineHtml extends Stmt { public function __construct(public string $text) {} }
final class Block extends Stmt { /** @param Stmt[] $stmts */ public function __construct(public array $stmts) {} }
final class Nop extends Stmt {}

final class If_ extends Stmt
{
    /**
     * @param Stmt[] $then
     * @param array<array{0: Expr, 1: Stmt[]}> $elseifs
     * @param Stmt[]|null $else
     */
    public function __construct(public Expr $cond, public array $then, public array $elseifs, public ?array $else) {}
}

final class While_ extends Stmt { public function __construct(public Expr $cond, public array $body) {} }
final class DoWhile extends Stmt { public function __construct(public array $body, public Expr $cond) {} }

final class For_ extends Stmt
{
    /** @param Expr[] $init @param Expr[] $cond @param Expr[] $step @param Stmt[] $body */
    public function __construct(public array $init, public array $cond, public array $step, public array $body) {}
}

final class Foreach_ extends Stmt
{
    public function __construct(public Expr $subject, public ?Expr $keyVar, public Expr $valueVar, public bool $byRef, public array $body) {}
}

final class SwitchCase extends Node { /** @param Stmt[] $body */ public function __construct(public ?Expr $cond, public array $body) {} }
final class Switch_ extends Stmt { /** @param SwitchCase[] $cases */ public function __construct(public Expr $subject, public array $cases) {} }

final class Goto_ extends Stmt { public function __construct(public string $label) {} }
final class Label extends Stmt { public function __construct(public string $name) {} }
final class Break_ extends Stmt { public function __construct(public int $levels = 1) {} }
final class Continue_ extends Stmt { public function __construct(public int $levels = 1) {} }
final class Return_ extends Stmt
{
    /** a return of a function that returns by reference (function &f()) */
    public bool $byRef = false;

    public function __construct(public ?Expr $expr) {}
}

final class FunctionDecl extends Stmt
{
    public ?string $returnType = null;
    /** attributes phpn acts on: lowercase short name ('deprecated', 'nodiscard') => Arg[] */
    public array $attrs = [];

    /** @param Param[] $params @param Stmt[] $body */
    public function __construct(public string $name, public array $params, public array $body, public bool $byRefReturn = false) {}
}

final class Unset_ extends Stmt { /** @param Expr[] $targets */ public function __construct(public array $targets) {} }
final class Global_ extends Stmt { /** @param string[] $names */ public function __construct(public array $names) {} }
final class StaticVar extends Stmt { /** @param array<array{0: string, 1: ?Expr}> $vars */ public function __construct(public array $vars) {} }
final class ConstDecl extends Stmt
{
    /** attributes phpn acts on (#[\Deprecated]): name => Arg[] */
    public array $attrs = [];

    /** @param array<array{0: string, 1: Expr}> $consts */
    public function __construct(public array $consts) {}
}

/* ======================= classes ======================= */

final class Vis
{
    public const PUBLIC = 1;
    public const PROTECTED = 2;
    public const PRIVATE = 4;

    public static function name(int $v): string
    {
        return match ($v) { self::PRIVATE => 'private', self::PROTECTED => 'protected', default => 'public' };
    }
}

final class ClassConst extends Node
{
    /** attributes phpn acts on (#[\Deprecated]): name => Arg[] */
    public array $attrs = [];
    public bool $final = false;

    public function __construct(public string $name, public Expr $value, public int $vis = Vis::PUBLIC) {}
}

final class PropDecl extends Node
{
    public function __construct(
        public string $name,
        public ?Expr $default,
        public int $vis,
        public bool $static,
        public bool $readonly,
        public ?string $type,
    ) {}

    /** asymmetric visibility: VIS_* of writes (0 = same as $vis) */
    public int $setVis = 0;
    /** attributes phpn acts on (#[\Override]): name => Arg[] */
    public array $attrs = [];
    public bool $final = false;
    public bool $abstract = false;
    /** property hooks: 'get'/'set' => true (their code is a MethodDecl named "$name::get" / "$name::set" in the class) */
    public array $hooks = [];
    /** hooked property without a backing value (no hook uses $this->name) */
    public bool $virtual = false;
}

final class MethodDecl extends Node
{
    public ?string $returnType = null;
    /** a property hook: the property name (the method is named "$prop::get" or "$prop::set") */
    public ?string $hookProp = null;
    /** attributes phpn acts on: lowercase short name ('deprecated', 'nodiscard') => Arg[] */
    public array $attrs = [];
    /** the trait that declares the method (copied into a class): closures in it are named after the trait */
    public ?string $traitName = null;
    /** function &name() */
    public bool $byRefReturn = false;

    /** @param Param[] $params @param Stmt[]|null $body */
    public function __construct(
        public string $name,
        public array $params,
        public ?array $body,
        public int $vis,
        public bool $static,
        public bool $abstract,
        public bool $final,
    ) {}
}

final class ClassDecl extends Stmt
{
    public const ABSTRACT = 1;
    public const INTERFACE = 2;
    public const FINAL = 4;
    public const READONLY = 8;
    public const TRAIT = 16;
    public const ENUM = 32;

    /** @var string[] used traits */
    public array $traits = [];
    /** @var array insteadof/as rules */
    public array $traitRules = [];
    /** @var array<array{0: string, 1: ?Expr, 2: int}> enum cases */
    public array $cases = [];
    public ?string $enumType = null;
    /** attributes phpn acts on (#[\Deprecated] on traits): name => Arg[] */
    public array $attrs = [];

    /**
     * @param string[] $interfaces
     * @param ClassConst[] $consts
     * @param PropDecl[] $props
     * @param MethodDecl[] $methods
     */
    public function __construct(
        public string $name,
        public ?string $parent,
        public array $interfaces,
        public int $flags,
        public array $consts,
        public array $props,
        public array $methods,
        public bool $isPrelude = false,
    ) {}
}

/** An argument of a built-in function checked against the parameter type PHP declares (made by the compiler) */
final class BuiltinArg extends Expr
{
    public function __construct(public Expr $value, public string $type, public string $fn, public int $pos, public string $param) {}
}

/** Class reference: a name (incl. self/static/parent) or a dynamic expression */
final class New_ extends Expr
{
    public ?ClassDecl $anonClass = null;
    /** @param Arg[] $args */
    public function __construct(public string|Expr $class, public array $args) {}
}
final class PropFetch extends Expr { public function __construct(public Expr $obj, public string|Expr $name, public bool $nullsafe = false) {} }
final class MethodCall extends Expr
{
    /** @param Arg[] $args */
    public function __construct(public Expr $obj, public string|Expr $name, public array $args, public bool $nullsafe = false) {}
}
final class StaticCall extends Expr { /** @param Arg[] $args */ public function __construct(public string|Expr $class, public string $name, public array $args) {} }
final class StaticPropFetch extends Expr { public function __construct(public string|Expr $class, public string $name) {} }
final class ClassConstFetch extends Expr { public function __construct(public string|Expr $class, public string $name) {} }
/** Foo::{$name}: a class constant whose name is computed at run time */
final class DynClassConstFetch extends Expr { public function __construct(public string|Expr $class, public Expr $name) {} }
final class Instanceof_ extends Expr { public function __construct(public Expr $expr, public string|Expr $class) {} }
/** @expr — suppress warnings */
final class Silence extends Expr { public function __construct(public Expr $expr) {} }
/** clone $x, clone($x, ['prop' => $value]) (PHP 8.5 clone with) */
final class Clone_ extends Expr { public function __construct(public Expr $expr, public ?Expr $with = null) {} }
final class Throw_ extends Expr { public function __construct(public Expr $expr) {} }
/** __CLASS__, __FUNCTION__, __METHOD__ — resolved from the compiler context */
final class MagicConst extends Expr { public function __construct(public string $name, public ?string $resolved = null) {} }

final class CatchClause extends Node { /** @param string[] $types @param Stmt[] $body */ public function __construct(public array $types, public ?string $var, public array $body) {} }
final class Try_ extends Stmt
{
    /** @param Stmt[] $body @param CatchClause[] $catches @param Stmt[]|null $finally */
    public function __construct(public array $body, public array $catches, public ?array $finally) {}
}

/* ======================= namespace and include ======================= */

/** namespace A\B; (body === null) or namespace A\B { ... } */
final class Namespace_ extends Stmt { /** @param Stmt[]|null $body */ public function __construct(public string $name, public ?array $body) {} }

/** use A\B as C; use function ...; use const ...; — items: [name, alias, kind] */
final class Use_ extends Stmt { /** @param array<array{0: string, 1: string, 2: string}> $items */ public function __construct(public array $items) {} }

/** include/require/include_once/require_once expression (expanded at compile time) */
final class Include_ extends Expr { public function __construct(public Expr $path, public string $kind) {} }

/** Expanded include: the file's code is inlined (variable scope is shared); $isEval: eval() of a constant string */
final class IncludeBlock extends Expr
{
    /** eval(): the code argument as written (the message of a failed assert(eval(...))) */
    public ?Expr $evalArg = null;
    /** a plain include/require: it sets the file's once flag (a later include_once skips the file) without checking it */
    public bool $setsOnceOnly = false;
    /** @param Stmt[] $stmts @param ?int $onceId global flag number for _once */
    public function __construct(public array $stmts, public ?int $onceId, public string $path, public bool $guardOnly = false,
        public bool $isEval = false) {}
}

/** include/require whose path is known only at run time: the path is looked up among the files compiled in (IncludeUnit) */
final class DynInclude extends Expr { public function __construct(public Expr $path, public string $kind) {} }

/** eval() of code known only at run time: the code is looked up among the eval units compiled in at build time */
final class DynEval extends Expr { public function __construct(public Expr $code) {} }

/**
 * A file that a DynInclude may load at run time (or code a DynEval may run), compiled as a separate function that shares
 * the caller's variables. $error: the unit could not be compiled; running it throws Error with this message.
 */
final class IncludeUnit extends Stmt
{
    /** @param Stmt[] $stmts */
    public function __construct(public string $path, public array $stmts, public ?int $onceId = null, public ?string $evalCode = null,
        public ?string $error = null) {}
}

/* ======================= generators ======================= */

final class Yield_ extends Expr { public function __construct(public ?Expr $key, public ?Expr $value) {} }
final class YieldFrom extends Expr { public function __construct(public Expr $expr) {} }
