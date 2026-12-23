<?php
// A small part of PHP's Reflection API, written in PHP on top of the class functions of the runtime: what libraries
// use most (class relations, instantiation, property visibility). Added when the program or a package mentions
// ReflectionClass / ReflectionProperty / ReflectionObject / ReflectionFunction / ReflectionMethod (module 'reflection'
// in src/Driver.php).

class ReflectionException extends Exception {}

interface Reflector extends Stringable {}

class ReflectionClass implements Stringable
{
    /** doc comments are not kept in the compiled program */
    public function getDocComment(): string|false
    {
        return false;
    }

    public string $name;

    public function __construct(object|string $objectOrClass)
    {
        if (is_object($objectOrClass)) {
            $this->name = get_class($objectOrClass);
            return;
        }
        $n = ltrim($objectOrClass, '\\');
        if (!class_exists($n) && !interface_exists($n) && !trait_exists($n)) {
            throw new ReflectionException("Class \"$n\" does not exist", -1);
        }
        $this->name = __class_name($n) ?? $n; // the class's own name (not an alias, in the case it was declared)
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getShortName(): string
    {
        $p = strrpos($this->name, '\\');
        return $p === false ? $this->name : substr($this->name, $p + 1);
    }

    public function getNamespaceName(): string
    {
        $p = strrpos($this->name, '\\');
        return $p === false ? '' : substr($this->name, 0, $p);
    }

    public function inNamespace(): bool
    {
        return str_contains($this->name, '\\');
    }

    public function isInterface(): bool
    {
        return interface_exists($this->name) && !class_exists($this->name);
    }

    public function isAbstract(): bool
    {
        return (__class_flags($this->name) & 3) === 1;
    }

    public function isFinal(): bool
    {
        return (__class_flags($this->name) & 4) !== 0;
    }

    public function isEnum(): bool
    {
        return (__class_flags($this->name) & 8) !== 0;
    }

    public function isTrait(): bool
    {
        return (__class_flags($this->name) & 16) !== 0;
    }

    /** a class that `new` can create: not abstract, an interface, a trait or an enum, and a public constructor */
    public function isInstantiable(): bool
    {
        if ((__class_flags($this->name) & (1 | 2 | 8 | 16)) !== 0) {
            return false;
        }
        $c = $this->getConstructor();
        return $c === null || $c->isPublic();
    }

    public function isCloneable(): bool
    {
        return (__class_flags($this->name) & (1 | 2 | 8 | 16)) === 0;
    }

    public function implementsInterface(ReflectionClass|string $interface): bool
    {
        $i = $interface instanceof ReflectionClass ? $interface->name : ltrim($interface, '\\');
        if (!interface_exists($i)) {
            throw new ReflectionException(class_exists($i) ? "$i is not an interface" : "Interface \"$i\" does not exist");
        }
        return strcasecmp($i, $this->name) === 0 || is_subclass_of($this->name, $i, true) || in_array(strtolower($i), array_map('strtolower', class_implements($this->name) ?: []), true);
    }

    public function isSubclassOf(ReflectionClass|string $class): bool
    {
        $c = $class instanceof ReflectionClass ? $class->name : ltrim($class, '\\');
        return is_subclass_of($this->name, $c, true);
    }

    public function isInstance(object $object): bool
    {
        return $object instanceof $this->name;
    }

    public function getParentClass(): ReflectionClass|false
    {
        $p = get_parent_class($this->name);
        return $p === false ? false : new ReflectionClass($p);
    }

    public function getInterfaceNames(): array
    {
        return array_values(class_implements($this->name) ?: []);
    }

    public function getTraitNames(): array
    {
        return array_values(class_uses($this->name) ?: []);
    }

    /** @return array<string, ReflectionClass> */
    public function getTraits(): array
    {
        $out = [];
        foreach (class_uses($this->name) ?: [] as $t) {
            $out[$t] = new ReflectionClass($t);
        }
        return $out;
    }

    public function hasMethod(string $name): bool
    {
        return method_exists($this->name, $name);
    }

    public function newInstanceWithoutConstructor(): object
    {
        return __new_without_ctor($this->name);
    }

    public function getMethod(string $name): ReflectionMethod
    {
        return new ReflectionMethod($this->name, $name);
    }

    public function getConstructor(): ?ReflectionMethod
    {
        return method_exists($this->name, '__construct') ? new ReflectionMethod($this->name, '__construct') : null;
    }

    public function getAttributes(?string $name = null, int $flags = 0): array
    {
        return ReflectionAttribute::__list('c:' . strtolower($this->name), Attribute::TARGET_CLASS, $name, $flags, 'ReflectionClass');
    }

    public function hasConstant(string $name): bool
    {
        foreach (__class_members($this->name)['consts'] ?? [] as [$n]) {
            if ($n === $name) {
                return true;
            }
        }
        return false;
    }

    public function getConstant(string $name): mixed
    {
        return $this->hasConstant($name) ? constant($this->name . '::' . $name) : false;
    }

    /** @return array<string, mixed> */
    public function getConstants(?int $filter = null): array
    {
        $out = [];
        foreach (__class_members($this->name)['consts'] ?? [] as [$n, $vis]) {
            if ($filter === null || ($vis & $filter)) {
                $out[$n] = constant($this->name . '::' . $n);
            }
        }
        return $out;
    }

    public function getReflectionConstant(string $name): ReflectionClassConstant|false
    {
        return $this->hasConstant($name) ? new ReflectionClassConstant($this->name, $name) : false;
    }

    /** @return ReflectionClassConstant[] */
    public function getReflectionConstants(?int $filter = null): array
    {
        $out = [];
        foreach (__class_members($this->name)['consts'] ?? [] as [$n, $vis]) {
            if ($filter === null || ($vis & $filter)) {
                $out[] = new ReflectionClassConstant($this->name, $n);
            }
        }
        return $out;
    }

    public function hasProperty(string $name): bool
    {
        return property_exists($this->name, $name);
    }

    public function getProperty(string $name): ReflectionProperty
    {
        return new ReflectionProperty($this->name, $name);
    }

    /** @return ReflectionProperty[] declared properties (static ones too); $filter: ReflectionProperty::IS_* bits */
    public function getProperties(?int $filter = null): array
    {
        $out = [];
        foreach (__class_members($this->name)['props'] ?? [] as [$n, $vis, $static, $decl]) {
            $mods = $vis | ($static ? ReflectionProperty::IS_STATIC : 0);
            if ($filter === null || ($mods & $filter)) {
                $out[] = ReflectionProperty::__fromMember($decl, $n, $vis, $static);
            }
        }
        return $out;
    }

    /** the static properties (a parent's private ones are not the class's) with their current values; an
     * uninitialized typed one is left out */
    public function getStaticProperties(): array
    {
        $out = [];
        foreach (__class_members($this->name)['props'] ?? [] as [$n, , $static]) {
            if ($static && ($v = __static_prop($this->name, $n, 0)) !== null && $v !== []) {
                $out[$n] = $v[0];
            }
        }
        return $out;
    }

    public function getStaticPropertyValue(string $name, mixed $default = null): mixed
    {
        $v = __static_prop($this->name, $name, 0);
        if ($v === null) {
            if (func_num_args() > 1) {
                return $default;
            }
            throw new ReflectionException("Property {$this->name}::\$$name does not exist");
        }
        if ($v === []) {
            if (func_num_args() > 1) {
                return $default;
            }
            throw new Error("Typed property {$this->name}::\$$name must not be accessed before initialization");
        }
        return $v[0];
    }

    public function setStaticPropertyValue(string $name, mixed $value): void
    {
        if (__static_prop($this->name, $name, 1, $value) === null) {
            throw new ReflectionException("Property {$this->name}::\$$name does not exist");
        }
    }

    /** the default values: static properties first, then the instance ones (those that have a default value) */
    public function getDefaultProperties(): array
    {
        $static = $instance = [];
        foreach (__class_members($this->name)['props'] ?? [] as $row) {
            [$n, , $isStatic, , , , $hasDefault, $default, , $flags] = $row + [9 => 0];
            if ($hasDefault && !($flags & 4)) {
                if ($isStatic) {
                    $static[$n] = $default;
                } else {
                    $instance[$n] = $default;
                }
            }
        }
        return $static + $instance;
    }

    /** @return ReflectionMethod[] $filter: ReflectionMethod::IS_* bits */
    public function getMethods(?int $filter = null): array
    {
        $out = [];
        foreach (__class_members($this->name)['methods'] ?? [] as [$n, $vis, $static, $decl, $abstract]) {
            $mods = $vis | ($static ? ReflectionMethod::IS_STATIC : 0) | ($abstract ? ReflectionMethod::IS_ABSTRACT : 0);
            if ($filter === null || ($mods & $filter)) {
                $out[] = new ReflectionMethod($this->name, $n);
            }
        }
        return $out;
    }

    /* ---- lazy objects (PHP 8.4; runtime/lazy.c) ---- */

    public const SKIP_INITIALIZATION_ON_SERIALIZE = 8;
    public const SKIP_DESTRUCTOR = 16;

    private function lazyOptions(int $options, string $fn, int $argn, bool $reset): void
    {
        if ($options & ~($reset ? 24 : 8)) {
            if (!$reset && !($options & ~24)) {
                throw new ReflectionException("ReflectionClass::$fn(): Argument #$argn (\$options) does not accept ReflectionClass::SKIP_DESTRUCTOR");
            }
            throw new ReflectionException("ReflectionClass::$fn(): Argument #$argn (\$options) contains invalid flags");
        }
    }

    private function lazyReset(object $object, callable $initializer, int $options, string $fn, bool $proxy): void
    {
        $this->lazyOptions($options, $fn, 3, true);
        if (!$object instanceof $this->name) {
            throw new TypeError("ReflectionClass::$fn(): Argument #1 (\$object) must be of type {$this->name}, " . get_debug_type($object) . ' given');
        }
        $state = __lazy_state($object);
        if ($state === 1 || $state === 2) {
            throw new ReflectionException('Object is already lazy');
        }
        if (!($options & self::SKIP_DESTRUCTOR) && $state === 0 && method_exists($object, '__destruct')) {
            $object->__destruct();
        }
        __lazy_make($object, $initializer, $options, $proxy, $this->name);
    }

    public function newLazyGhost(callable $initializer, int $options = 0): object
    {
        $this->lazyOptions($options, 'newLazyGhost', 2, false);
        return __lazy_make($this->name, $initializer, $options, false, $this->name);
    }

    public function newLazyProxy(callable $factory, int $options = 0): object
    {
        $this->lazyOptions($options, 'newLazyProxy', 2, false);
        return __lazy_make($this->name, $factory, $options, true, $this->name);
    }

    public function resetAsLazyGhost(object $object, callable $initializer, int $options = 0): void
    {
        $this->lazyReset($object, $initializer, $options, 'resetAsLazyGhost', false);
    }

    public function resetAsLazyProxy(object $object, callable $factory, int $options = 0): void
    {
        $this->lazyReset($object, $factory, $options, 'resetAsLazyProxy', true);
    }

    public function initializeLazyObject(object $object): object
    {
        return __lazy_init($object, false);
    }

    public function markLazyObjectAsInitialized(object $object): object
    {
        return __lazy_init($object, true);
    }

    public function isUninitializedLazyObject(object $object): bool
    {
        $state = __lazy_state($object);
        return $state === 1 || $state === 2;
    }

    public function getLazyInitializer(object $object): ?callable
    {
        return __lazy_initializer($object);
    }

    public function newInstance(mixed ...$args): object
    {
        $c = $this->name;
        return new $c(...$args);
    }

    public function newInstanceArgs(array $args = []): object
    {
        $c = $this->name;
        return new $c(...$args);
    }

    public function __toString(): string
    {
        return "Class [ <user> class {$this->name} ] {}\n";
    }
}

class ReflectionObject extends ReflectionClass
{
    private object $object;

    public function __construct(object $object)
    {
        parent::__construct($object);
        $this->object = $object;
    }

    public function getProperty(string $name): ReflectionProperty
    {
        return new ReflectionProperty($this->object, $name);
    }

    public function hasProperty(string $name): bool
    {
        return property_exists($this->object, $name);
    }

    /** the declared properties, then the object's dynamic ones (public) */
    public function getProperties(?int $filter = null): array
    {
        $out = parent::getProperties($filter);
        if ($filter === null || ($filter & ReflectionProperty::IS_PUBLIC)) {
            foreach (get_object_vars($this->object) as $n => $_) {
                if (!property_exists($this->name, (string)$n)) {
                    $out[] = new ReflectionProperty($this->object, (string)$n);
                }
            }
        }
        return $out;
    }
}

class ReflectionProperty implements Stringable
{
    /** doc comments are not kept in the compiled program */
    public function getDocComment(): string|false
    {
        return false;
    }

    public const IS_STATIC = 16;
    public const IS_READONLY = 128;
    public const IS_PUBLIC = 1;
    public const IS_PROTECTED = 2;
    public const IS_PRIVATE = 4;

    public string $name;
    public string $class;
    private ?object $object;
    /** visibility and static, when known (ReflectionClass::getProperties()) */
    private ?int $vis = null;
    private bool $static = false;

    public function getAttributes(?string $name = null, int $flags = 0): array
    {
        return ReflectionAttribute::__list('p:' . strtolower($this->class) . '::' . $this->name, Attribute::TARGET_PROPERTY, $name, $flags, 'ReflectionProperty');
    }

    /** @internal */
    public static function __fromMember(string $class, string $name, int $vis, bool $static): self
    {
        $p = (new ReflectionClass(self::class))->newInstanceWithoutConstructor();
        $p->object = null;
        $p->class = $class;
        $p->name = $name;
        $p->vis = $vis;
        $p->static = $static;
        return $p;
    }

    public function __construct(object|string $class, string $property)
    {
        $this->object = is_object($class) ? $class : null;
        $this->class = is_object($class) ? get_class($class) : ltrim($class, '\\');
        if (!property_exists($this->object ?? $this->class, $property)) {
            throw new ReflectionException("Property {$this->class}::\$$property does not exist");
        }
        if (property_exists($this->class, $property)) {
            // a declared property: as the class sees it (a private property of a parent class is not one of its own)
            $found = false;
            foreach (__class_members($this->class)['props'] ?? [] as [$n, $vis, $static, $decl]) {
                if ($n === $property) {
                    [$found, $this->vis, $this->static, $this->class] = [true, $vis, $static, $decl];
                    break;
                }
            }
            if (!$found) {
                throw new ReflectionException("Property {$this->class}::\$$property does not exist");
            }
        }
        $this->name = $property;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function isStatic(): bool
    {
        return $this->static;
    }

    public function getDeclaringClass(): ReflectionClass
    {
        return new ReflectionClass($this->class);
    }

    public function getModifiers(): int
    {
        return ($this->vis ?? ($this->isPublic() ? self::IS_PUBLIC : self::IS_PRIVATE)) | ($this->static ? self::IS_STATIC : 0);
    }

    /** public: visible from outside the class (this class is outside every user class) */
    public function isPublic(): bool
    {
        if ($this->vis !== null) {
            return $this->vis === self::IS_PUBLIC;
        }
        if ($this->object !== null && array_key_exists($this->name, get_object_vars($this->object))) {
            return true;
        }
        return array_key_exists($this->name, get_class_vars($this->class));
    }

    public function isPrivate(): bool
    {
        return $this->vis !== null ? $this->vis === self::IS_PRIVATE : !$this->isPublic();
    }

    public function isProtected(): bool
    {
        return $this->vis === self::IS_PROTECTED;
    }

    /** PHP 8.4: a property the object has but its class does not declare */
    public function isDynamic(): bool
    {
        return !property_exists($this->class, $this->name);
    }

    public function getValue(?object $object = null): mixed
    {
        $o = $object ?? $this->object;
        $n = $this->name;
        // in the scope of the declaring class, so private and protected properties are readable as in PHP
        return \Closure::bind(fn () => $this->$n, $o, $this->class)();
    }

    public function setValue(mixed $objectOrValue, mixed $value = null): void
    {
        $n = $this->name;
        \Closure::bind(function () use ($n, $value) {
            $this->$n = $value;
        }, $objectOrValue, $this->class)();
    }

    public function setAccessible(bool $accessible): void
    {
    }

    /** the row of __class_members() for this property (null: a dynamic property) */
    private function row(): ?array
    {
        foreach (__class_members($this->class)['props'] ?? [] as $row) {
            if ($row[0] === $this->name && $row[3] === $this->class) {
                return $row;
            }
        }
        return null;
    }

    public function hasType(): bool
    {
        return ($this->row()[4] ?? null) !== null;
    }

    public function getType(): ?ReflectionType
    {
        $t = $this->row()[4] ?? null;
        return $t === null ? null : ReflectionType::of($t);
    }

    public function isReadOnly(): bool
    {
        return (bool)($this->row()[5] ?? false);
    }

    public function isDefault(): bool
    {
        return $this->row() !== null;
    }

    public function hasDefaultValue(): bool
    {
        return (bool)($this->row()[6] ?? false);
    }

    public function getDefaultValue(): mixed
    {
        return $this->row()[7] ?? null;
    }

    /** whether the property has a value: a typed property before its first assignment, or one unset(), has none */
    public function isInitialized(?object $object = null): bool
    {
        if ($this->isStaticProp()) {
            return __static_prop($this->class, $this->name, 0) !== [];
        }
        if ($object === null) {
            throw new TypeError('ReflectionProperty::isInitialized(): Argument #1 ($object) must be provided for instance properties');
        }
        if (!$object instanceof $this->class) {
            throw new ReflectionException('Given object is not an instance of the class this property was declared in');
        }
        $n = $this->name;
        return \Closure::bind(fn () => array_key_exists($n, get_object_vars($this)), $object, $this->class)();
    }

    /** lazy objects (PHP 8.4): the property is not initialized by the initializer; it gets its default value */
    public function skipLazyInitialization(object $object): void
    {
        $this->lazyProp($object, 'skipLazyInitialization', 0, null);
    }

    public function setRawValueWithoutLazyInitialization(object $object, mixed $value): void
    {
        $this->lazyProp($object, 'setRawValueWithoutLazyInitialization', 1, $value);
    }

    public function isLazy(object $object): bool
    {
        return !$this->isStaticProp() && __lazy_prop($object, $this->class, $this->name, 2, null) === 1;
    }

    private function isStaticProp(): bool
    {
        if ($this->static) {
            return true;
        }
        foreach (__class_members($this->class)['props'] ?? [] as [$n, , $static]) {
            if ($n === $this->name) {
                return $static;
            }
        }
        return false;
    }

    private function lazyProp(object $object, string $fn, int $op, mixed $value): void
    {
        $what = "{$this->class}::\${$this->name}";
        if ($this->isStaticProp()) {
            throw new ReflectionException("Cannot use $fn() on static property $what");
        }
        $r = __lazy_prop($object, $this->class, $this->name, $op, $value);
        if ($r === -1) {
            throw new ReflectionException("Cannot use $fn() on dynamic property $what");
        }
        if ($r === -2) {
            throw new ReflectionException("Cannot use $fn() on virtual property $what");
        }
    }

    public function __toString(): string
    {
        foreach (__class_members($this->class)['props'] ?? [] as $row) {
            if ($row[0] !== $this->name || $row[3] !== $this->class) {
                continue;
            }
            [, $vis, $static, , $type, $readonly, $hasDefault, $default, $setVis, $flags] = $row + [4 => null, false, false, null, 0, 0];
            // private(set) makes a property final
            $s = 'Property [ ' . ($setVis === 4 ? 'final ' : '') . [1 => 'public ', 2 => 'protected ', 4 => 'private '][$vis];
            $s .= [2 => 'protected(set) ', 4 => 'private(set) '][$setVis] ?? '';
            $s .= ($static ? 'static ' : '') . ($readonly ? 'readonly ' : '') . (($flags & 4) ? 'virtual ' : '');
            $s .= ($type !== null ? "$type " : '') . '$' . $this->name;
            if ($hasDefault) {
                $s .= ' = ' . self::defaultString($default);
            }
            if ($flags & 3) {
                $s .= ' {' . (($flags & 1) ? ' get;' : '') . (($flags & 2) ? ' set;' : '') . ' }';
            }
            return "$s ]\n";
        }
        return "Property [ <dynamic> public \${$this->name} ]\n";
    }

    /** a default value as ReflectionProperty::__toString() shows it */
    private static function defaultString(mixed $v): string
    {
        if (is_array($v)) {
            $list = array_is_list($v);
            $parts = [];
            foreach ($v as $k => $x) {
                $parts[] = ($list ? '' : (is_int($k) ? $k : var_export($k, true)) . ' => ') . self::defaultString($x);
            }
            return '[' . implode(', ', $parts) . ']';
        }
        if (is_object($v)) {
            return $v instanceof UnitEnum ? get_class($v) . '::' . $v->name : 'object(' . get_class($v) . ')';
        }
        return $v === null ? 'NULL' : var_export($v, true);
    }
}

/**
 * ReflectionReference: phpn arrays hold values, never PHP references (`$a[0] = &$x`), so fromArrayElement() always
 * returns null, which is what PHP returns for an element that is not a reference.
 */
final class ReflectionReference
{
    private function __construct(private string $id)
    {
    }

    public static function fromArrayElement(array $array, int|string $key): ?ReflectionReference
    {
        if (!array_key_exists($key, $array)) {
            throw new ReflectionException('Array key not found');
        }
        return null;
    }

    public function getId(): string
    {
        return $this->id;
    }
}

/** the common parent of ReflectionFunction and ReflectionMethod (for type declarations; the methods are in each) */
abstract class ReflectionFunctionAbstract implements Reflector
{
    /** the key of its attributes in __phpn_attr_table() (src/AttrLower.php) */
    abstract protected function attrKey(): string;

    /** doc comments are not kept in the compiled program */
    public function getDocComment(): string|false
    {
        return false;
    }

    public function getAttributes(?string $name = null, int $flags = 0): array
    {
        return ReflectionAttribute::__list($this->attrKey(), $this instanceof ReflectionMethod ? Attribute::TARGET_METHOD : Attribute::TARGET_FUNCTION,
            $name, $flags, 'ReflectionFunctionAbstract');
    }
}

/**
 * ReflectionFunction for user functions and closures: name and parameters (names, optional, variadic, by-reference,
 * declared types and constant default values). Built-in functions throw ReflectionException.
 */
class ReflectionFunction extends ReflectionFunctionAbstract
{
    public string $name;
    private Closure|string $fn;
    /** @var array<array{0: string, 1: bool, 2: bool, 3: bool}> */
    private array $params;

    public function __construct(Closure|string $function)
    {
        $info = __fn_params($function);
        if ($info === null) {
            if (is_string($function)) {
                $n = ltrim($function, '\\');
                if (!function_exists($n)) {
                    throw new ReflectionException("Function $n() does not exist");
                }
                throw new ReflectionException("Function $n() is a built-in function (not supported by phpn's ReflectionFunction)");
            }
            $info = ['name' => '{closure}', 'params' => []];
        }
        $this->name = $info['name'];
        $this->params = $info['params'];
        $this->fn = $function;
        $this->where = isset($info['file']) ? $info['file'] . ':' . $info['line'] : '';
    }

    /** a closure's file and line (when the program reflects attributes of closures) */
    private string $where = '';

    protected function attrKey(): string
    {
        return str_starts_with($this->name, '{closure') ? 'l:' . $this->where : 'f:' . strtolower($this->name);
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getShortName(): string
    {
        $p = strrpos($this->name, '\\');
        return $p === false ? $this->name : substr($this->name, $p + 1);
    }

    public function isClosure(): bool
    {
        return str_starts_with($this->name, '{closure');
    }

    public function isAnonymous(): bool
    {
        return str_starts_with($this->name, '{closure');
    }

    /** the class a closure is bound to is not recorded: always null */
    public function getClosureScopeClass(): ?ReflectionClass
    {
        return null;
    }

    public function getClosureThis(): ?object
    {
        return null;
    }

    /** the variables a closure captured (`use (...)`, or those an arrow function reads), name => value */
    public function getClosureUsedVariables(): array
    {
        return $this->fn instanceof Closure ? __closure_uses($this->fn) : [];
    }

    public function isUserDefined(): bool
    {
        return true;
    }

    public function isInternal(): bool
    {
        return false;
    }

    public function isVariadic(): bool
    {
        $n = count($this->params);
        return $n > 0 && $this->params[$n - 1][2];
    }

    public function getNumberOfParameters(): int
    {
        return count($this->params);
    }

    public function getNumberOfRequiredParameters(): int
    {
        $required = 0;
        foreach ($this->params as $i => $p) {
            if (!$p[1] && !$p[2]) {
                $required = $i + 1;
            }
        }
        return $required;
    }

    /** @return ReflectionParameter[] */
    public function getParameters(): array
    {
        $out = [];
        $required = $this->getNumberOfRequiredParameters();
        foreach ($this->params as $i => $p) {
            [$type, $hasDefault, $default] = ReflectionMethod::typeAndDefault($p[4]);
            $out[] = new ReflectionParameter($p[0], $i, $i >= $required, $p[2], $p[3], $type, $default, $hasDefault,
                null, $this->name, $this->attrKey());
        }
        return $out;
    }

    public function invoke(mixed ...$args): mixed
    {
        return ($this->fn)(...$args);
    }

    public function invokeArgs(array $args = []): mixed
    {
        return ($this->fn)(...$args);
    }

    public function getClosure(): Closure
    {
        return $this->fn instanceof Closure ? $this->fn : Closure::fromCallable($this->fn);
    }

    public function __toString(): string
    {
        return "Function [ <user> function {$this->name} ] {}\n";
    }
}

class ReflectionParameter implements Stringable
{
    public function __construct(public string $name, private int $position, private bool $optional,
        private bool $variadic, private bool $byRef, private ?string $type = null, private mixed $default = null,
        private bool $hasDefault = false, private ?string $class = null, private string $function = '', private string $attrKey = '')
    {
    }

    /** the class that declares the function (null for a plain function or closure) */
    public function getDeclaringClass(): ?ReflectionClass
    {
        return $this->class === null ? null : new ReflectionClass($this->class);
    }

    public function getDeclaringFunction(): ReflectionFunctionAbstract
    {
        return $this->class === null ? new ReflectionFunction($this->function) : new ReflectionMethod($this->class, $this->function);
    }

    /** the default value when it is a constant expression (null, bool, number, string, []); null for any other expression */
    public function getDefaultValue(): mixed
    {
        if (!$this->isDefaultValueAvailable()) {
            throw new ReflectionException('Internal error: Failed to retrieve the default value');
        }
        return $this->default;
    }

    public function isDefaultValueConstant(): bool
    {
        return false;
    }

    public function getAttributes(?string $name = null, int $flags = 0): array
    {
        return ReflectionAttribute::__list($this->attrKey . '#' . $this->position, Attribute::TARGET_PARAMETER, $name, $flags, 'ReflectionParameter');
    }

    public function isPromoted(): bool
    {
        return false;
    }

    public function hasType(): bool
    {
        return $this->type !== null;
    }

    public function getType(): ?ReflectionType
    {
        return $this->type === null ? null : ReflectionType::of($this->type);
    }

    public function allowsNull(): bool
    {
        return $this->type === null || (new ReflectionNamedType($this->type))->allowsNull();
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getPosition(): int
    {
        return $this->position;
    }

    public function isOptional(): bool
    {
        return $this->optional;
    }

    public function isDefaultValueAvailable(): bool
    {
        return $this->hasDefault || ($this->optional && !$this->variadic);
    }

    public function isVariadic(): bool
    {
        return $this->variadic;
    }

    public function isPassedByReference(): bool
    {
        return $this->byRef;
    }

    public function canBePassedByValue(): bool
    {
        return !$this->byRef;
    }

    public function __toString(): string
    {
        return 'Parameter #' . $this->position . ' [ <' . ($this->optional ? 'optional' : 'required') . '> $' . $this->name . ' ]';
    }
}

/** ReflectionMethod: name, modifiers, parameters (names and kinds) and the declared return type */
class ReflectionMethod extends ReflectionFunctionAbstract
{
    protected function attrKey(): string
    {
        return 'm:' . strtolower($this->class) . '::' . strtolower($this->name);
    }

    public const IS_STATIC = 16;
    public const IS_PUBLIC = 1;
    public const IS_PROTECTED = 2;
    public const IS_PRIVATE = 4;
    public const IS_ABSTRACT = 64;
    public const IS_FINAL = 32;

    public string $name;
    public string $class;
    private array $info;

    public function __construct(object|string $objectOrMethod, ?string $method = null)
    {
        if ($method === null) {
            if (!is_string($objectOrMethod) || !str_contains($objectOrMethod, '::')) {
                throw new ReflectionException('ReflectionMethod::__construct(): Argument #1 ($objectOrMethod) must be a valid method name');
            }
            [$objectOrMethod, $method] = explode('::', $objectOrMethod, 2);
        }
        $cls = is_object($objectOrMethod) ? get_class($objectOrMethod) : ltrim($objectOrMethod, '\\');
        if (is_string($objectOrMethod) && !class_exists($cls) && !interface_exists($cls) && !trait_exists($cls)) {
            throw new ReflectionException("Class \"$cls\" does not exist", -1);
        }
        $info = __method_info($objectOrMethod, $method);
        if ($info === null) {
            throw new ReflectionException('Method ' . $cls . '::' . $method . '() does not exist');
        }
        $this->info = $info;
        $this->name = $info['name'];
        $this->class = $info['class'];
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getShortName(): string
    {
        return $this->name;
    }

    public function getDeclaringClass(): ReflectionClass
    {
        return new ReflectionClass($this->class);
    }

    public function isStatic(): bool
    {
        return $this->info['static'];
    }

    public function isAbstract(): bool
    {
        return $this->info['abstract'];
    }

    public function isPublic(): bool
    {
        return $this->info['vis'] === 1;
    }

    public function isProtected(): bool
    {
        return $this->info['vis'] === 2;
    }

    public function isPrivate(): bool
    {
        return $this->info['vis'] === 4;
    }

    public function isConstructor(): bool
    {
        return strtolower($this->name) === '__construct';
    }

    public function isUserDefined(): bool
    {
        return true;
    }

    public function isInternal(): bool
    {
        return false;
    }

    public function getModifiers(): int
    {
        return $this->info['vis'] | ($this->info['static'] ? self::IS_STATIC : 0) | ($this->info['abstract'] ? self::IS_ABSTRACT : 0);
    }

    public function hasReturnType(): bool
    {
        return $this->info['returnType'] !== null;
    }

    public function getReturnType(): ?ReflectionNamedType
    {
        return $this->info['returnType'] === null ? null : new ReflectionNamedType($this->info['returnType']);
    }

    public function isVariadic(): bool
    {
        $n = count($this->info['params']);
        return $n > 0 && $this->info['params'][$n - 1][2];
    }

    public function getNumberOfParameters(): int
    {
        return count($this->info['params']);
    }

    public function getNumberOfRequiredParameters(): int
    {
        $required = 0;
        foreach ($this->info['params'] as $i => $p) {
            if (!$p[1] && !$p[2]) {
                $required = $i + 1;
            }
        }
        return $required;
    }

    /** @return ReflectionParameter[] */
    public function getParameters(): array
    {
        $out = [];
        $required = $this->getNumberOfRequiredParameters();
        foreach ($this->info['params'] as $i => $p) {
            [$type, $hasDefault, $default] = self::typeAndDefault($p[4]);
            $out[] = new ReflectionParameter($p[0], $i, $i >= $required, $p[2], $p[3], $type, $default, $hasDefault,
                $this->class, $this->name, $this->attrKey());
        }
        return $out;
    }

    public function setAccessible(bool $accessible): void
    {
    }

    /** lazy objects (PHP 8.4): the property is not initialized by the initializer; it gets its default value */
    public function skipLazyInitialization(object $object): void
    {
        $this->lazyProp($object, 'skipLazyInitialization', 0, null);
    }

    public function setRawValueWithoutLazyInitialization(object $object, mixed $value): void
    {
        $this->lazyProp($object, 'setRawValueWithoutLazyInitialization', 1, $value);
    }

    public function isLazy(object $object): bool
    {
        return !$this->isStaticProp() && __lazy_prop($object, $this->class, $this->name, 2, null) === 1;
    }

    private function isStaticProp(): bool
    {
        if ($this->static) {
            return true;
        }
        foreach (__class_members($this->class)['props'] ?? [] as [$n, , $static]) {
            if ($n === $this->name) {
                return $static;
            }
        }
        return false;
    }

    private function lazyProp(object $object, string $fn, int $op, mixed $value): void
    {
        $what = "{$this->class}::\${$this->name}";
        if ($this->isStaticProp()) {
            throw new ReflectionException("Cannot use $fn() on static property $what");
        }
        $r = __lazy_prop($object, $this->class, $this->name, $op, $value);
        if ($r === -1) {
            throw new ReflectionException("Cannot use $fn() on dynamic property $what");
        }
        if ($r === -2) {
            throw new ReflectionException("Cannot use $fn() on virtual property $what");
        }
    }

    /**
     * A parameter's type as __method_info / __fn_params give it: "type", or "type\0default" with the default value
     * encoded (runtime/phpn.h: "n", "b0"/"b1", "i<int>", "f<float>", "s<string>", "a", "u" for an expression).
     * @return array{0: ?string, 1: bool, 2: mixed} type, has a recorded default, the default
     */
    public static function typeAndDefault(?string $t): array
    {
        if ($t === null || !str_contains($t, "\0")) {
            return [$t, false, null];
        }
        [$type, $enc] = explode("\0", $t, 2);
        $v = substr($enc, 1);
        $default = match ($enc[0]) {
            'b' => $v === '1',
            'i' => (int)$v,
            'f' => (float)$v,
            's' => $v,
            'a' => [],
            default => null,
        };
        return [$type === '' ? null : $type, true, $default];
    }

    public function invoke(?object $object = null, mixed ...$args): mixed
    {
        return $this->invokeArgs($object, $args);
    }

    public function invokeArgs(?object $object = null, array $args = []): mixed
    {
        $target = $this->info['static'] ? $this->class : $object;
        return [$target, $this->name](...$args);
    }

    public function getClosure(?object $object = null): Closure
    {
        return Closure::fromCallable([$this->info['static'] ? $this->class : $object, $this->name]);
    }

    public function __toString(): string
    {
        return "Method [ <user> public method {$this->name} ] {}\n";
    }
}

/**
 * An attribute of a declaration. The compiler keeps the attributes of a program that uses Reflection
 * (src/AttrLower.php): __phpn_attr_table() lists them per declaration, and their arguments are evaluated when they are
 * asked for, as in PHP.
 */
final class ReflectionAttribute implements Reflector
{
    public const IS_INSTANCEOF = 2;

    /** the built-in attribute classes: lowercase name => Attribute flags */
    private const INTERNAL = ['attribute' => 1, 'returntypewillchange' => 4, 'allowdynamicproperties' => 1,
        'sensitiveparameter' => 32, 'deprecated' => 87, 'override' => 28, 'nodiscard' => 6, 'delayedtargetvalidation' => 127];
    private const TARGETS = [1 => 'class', 2 => 'function', 4 => 'method', 8 => 'property', 16 => 'class constant',
        32 => 'parameter', 64 => 'constant'];

    public string $name;

    /** what var_dump() does not show: object => [arguments callable, target, repeated] */
    private static ?WeakMap $info = null;

    private function __construct(string $name, mixed $thunk, int $target, bool $repeated)
    {
        $this->name = $name;
        self::$info ??= new WeakMap();
        self::$info[$this] = [$thunk, $target, $repeated];
    }

    /** @internal getAttributes() of a declaration ($key: see src/AttrLower.php) */
    public static function __list(string $key, int $target, ?string $name, int $flags, string $fn): array
    {
        if ($flags & ~self::IS_INSTANCEOF) {
            throw new ValueError("$fn::getAttributes(): Argument #2 (\$flags) must be a valid attribute filter flag");
        }
        if ($name !== null) {
            $name = ltrim($name, '\\');
            if (($flags & self::IS_INSTANCEOF) && !class_exists($name) && !interface_exists($name)) {
                throw new Error("Class \"$name\" not found");
            }
        }
        $rows = __phpn_attr_table()[$key] ?? [];
        $count = [];
        foreach ($rows as $r) {
            $lc = strtolower($r[0]);
            $count[$lc] = ($count[$lc] ?? 0) + 1;
        }
        $out = [];
        foreach ($rows as $r) {
            if ($name !== null) {
                if ($flags & self::IS_INSTANCEOF) {
                    if (!(class_exists($r[0]) || interface_exists($r[0])) || !is_a($r[0], $name, true)) {
                        continue;
                    }
                } elseif (strcasecmp($r[0], $name) !== 0) {
                    continue;
                }
            }
            $out[] = new ReflectionAttribute($r[0], $r[1], $target, $count[strtolower($r[0])] > 1);
        }
        return $out;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getTarget(): int
    {
        return self::$info[$this][1];
    }

    public function isRepeated(): bool
    {
        return self::$info[$this][2];
    }

    public function getArguments(): array
    {
        $thunk = self::$info[$this][0];
        return $thunk === null ? [] : call_user_func($thunk);
    }

    public function newInstance(): object
    {
        $n = $this->name;
        if (!class_exists($n)) {
            throw new Error("Attribute class \"$n\" not found");
        }
        $lc = strtolower(ltrim($n, '\\'));
        $flags = self::INTERNAL[$lc] ?? null;
        if ($flags === null) {
            foreach (__phpn_attr_table()['c:' . strtolower(__class_name($n) ?? $n)] ?? [] as $r) {
                if (strcasecmp($r[0], 'Attribute') === 0) {
                    $a = $r[1] === null ? [] : call_user_func($r[1]);
                    $flags = $a[0] ?? $a['flags'] ?? Attribute::TARGET_ALL;
                    if (!is_int($flags)) {
                        throw new Error('Attribute::__construct(): Argument #1 ($flags) must be of type int, ' . get_debug_type($flags) . ' given');
                    }
                    if ($flags & ~(Attribute::TARGET_ALL | Attribute::IS_REPEATABLE)) {
                        throw new Error('Invalid attribute flags specified');
                    }
                    break;
                }
            }
            if ($flags === null) {
                throw new Error("Attempting to use non-attribute class \"$n\" as attribute");
            }
        }
        [$thunk, $target, $repeated] = self::$info[$this];
        if (!($flags & $target)) {
            $allowed = [];
            foreach (self::TARGETS as $bit => $t) {
                if ($flags & $bit) {
                    $allowed[] = $t;
                }
            }
            throw new Error("Attribute \"$n\" cannot target " . self::TARGETS[$target] . ' (allowed targets: ' . implode(', ', $allowed) . ')');
        }
        if ($repeated && !($flags & Attribute::IS_REPEATABLE)) {
            throw new Error("Attribute \"$n\" must not be repeated");
        }
        return $thunk === null ? new $n() : call_user_func($thunk, $n);
    }

    public function __toString(): string
    {
        $args = $this->getArguments();
        $s = "Attribute [ {$this->name} ]";
        if ($args) {
            $s .= " {\n  - Arguments [" . count($args) . "] {\n";
            $i = 0;
            foreach ($args as $k => $v) {
                $s .= "    Argument #$i [ " . (is_string($k) ? "$k = " : '') . var_export($v, true) . " ]\n";
                $i++;
            }
            $s .= "  }\n}";
        }
        return $s . "\n";
    }
}

/** a class constant or an enum case */
class ReflectionClassConstant implements Reflector
{
    public const IS_PUBLIC = 1;
    public const IS_PROTECTED = 2;
    public const IS_PRIVATE = 4;
    public const IS_FINAL = 32;

    public string $name;
    public string $class;
    private int $vis = 1;

    public function __construct(object|string $class, string $constant)
    {
        $cls = is_object($class) ? get_class($class) : ltrim($class, '\\');
        if (!class_exists($cls) && !interface_exists($cls) && !trait_exists($cls) && !enum_exists($cls)) {
            throw new ReflectionException("Class \"$cls\" does not exist", -1);
        }
        foreach (__class_members($cls)['consts'] ?? [] as [$n, $vis, $decl]) {
            if ($n === $constant) {
                $this->name = $n;
                $this->vis = $vis;
                $this->class = $decl;
                return;
            }
        }
        throw new ReflectionException("Constant $cls::$constant does not exist");
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getValue(): mixed
    {
        return constant($this->class . '::' . $this->name);
    }

    public function getDeclaringClass(): ReflectionClass
    {
        return new ReflectionClass($this->class);
    }

    public function getModifiers(): int
    {
        return $this->vis;
    }

    public function isPublic(): bool
    {
        return $this->vis === self::IS_PUBLIC;
    }

    public function isProtected(): bool
    {
        return $this->vis === self::IS_PROTECTED;
    }

    public function isPrivate(): bool
    {
        return $this->vis === self::IS_PRIVATE;
    }

    public function isFinal(): bool
    {
        return false;
    }

    public function isEnumCase(): bool
    {
        $v = $this->getValue();
        return $v instanceof UnitEnum && get_class($v) === $this->class && $v->name === $this->name;
    }

    public function isDeprecated(): bool
    {
        return false;
    }

    public function getDocComment(): string|false
    {
        return false;
    }

    public function getAttributes(?string $name = null, int $flags = 0): array
    {
        return ReflectionAttribute::__list('k:' . strtolower($this->class) . '::' . $this->name, Attribute::TARGET_CLASS_CONSTANT, $name, $flags, 'ReflectionClassConstant');
    }

    public function __toString(): string
    {
        $v = $this->getValue();
        return 'Constant [ ' . ['', 'public', 'protected', '', 'private'][$this->vis] . ' ' . get_debug_type($v) . ' ' . $this->name
            . ' ] { ' . (is_scalar($v) ? (is_bool($v) ? ($v ? 'true' : 'false') : $v) : (is_array($v) ? 'Array' : 'Object')) . " }\n";
    }
}

/** a global constant (const X = ... / define()) */
final class ReflectionConstant implements Reflector
{
    public string $name;

    public function __construct(string $name)
    {
        $n = ltrim($name, '\\');
        if (!defined($n)) {
            throw new ReflectionException("Constant \"$n\" does not exist");
        }
        $this->name = $n;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getNamespaceName(): string
    {
        $p = strrpos($this->name, '\\');
        return $p === false ? '' : substr($this->name, 0, $p);
    }

    public function getShortName(): string
    {
        $p = strrpos($this->name, '\\');
        return $p === false ? $this->name : substr($this->name, $p + 1);
    }

    public function getValue(): mixed
    {
        return constant($this->name);
    }

    public function isDeprecated(): bool
    {
        return false;
    }

    public function getAttributes(?string $name = null, int $flags = 0): array
    {
        return ReflectionAttribute::__list('g:' . $this->name, Attribute::TARGET_CONSTANT, $name, $flags, 'ReflectionConstant');
    }

    public function __toString(): string
    {
        $v = $this->getValue();
        return 'Constant [ ' . get_debug_type($v) . ' ' . $this->name . ' ] { ' . (is_scalar($v) ? $v : '') . " }\n";
    }
}

abstract class ReflectionType implements Stringable
{
    /** a declared type as Reflection reports it: A|B (more than one type besides null) is a ReflectionUnionType */
    public static function of(string $type): ReflectionType
    {
        $parts = array_filter(explode('|', ltrim($type, '?')), fn ($t) => strtolower($t) !== 'null');
        return count($parts) > 1 && !str_contains($type, '&') ? new ReflectionUnionType($type) : new ReflectionNamedType($type);
    }

    abstract public function allowsNull(): bool;
}

class ReflectionUnionType extends ReflectionType
{
    public function __construct(private string $type)
    {
    }

    /** @return ReflectionNamedType[] */
    public function getTypes(): array
    {
        return array_map(fn ($t) => new ReflectionNamedType($t), explode('|', ltrim($this->type, '\\')));
    }

    public function allowsNull(): bool
    {
        return in_array('null', array_map('strtolower', explode('|', $this->type)), true);
    }

    public function __toString(): string
    {
        return ltrim($this->type, '\\');
    }
}

class ReflectionNamedType extends ReflectionType
{
    public function __construct(private string $type)
    {
    }

    public function getName(): string
    {
        $parts = array_filter(explode('|', ltrim($this->type, '?\\')), fn ($t) => strtolower($t) !== 'null');
        return count($parts) === 1 ? ltrim(reset($parts), '\\') : ltrim($this->type, '?\\');
    }

    public function allowsNull(): bool
    {
        $t = strtolower($this->type);
        return $t[0] === '?' || $t === 'mixed' || $t === 'null' || str_contains($t, '|null') || str_contains($t, 'null|');
    }

    public function isBuiltin(): bool
    {
        return in_array(strtolower($this->getName()), ['int', 'float', 'string', 'bool', 'array', 'mixed', 'void', 'null',
            'callable', 'iterable', 'object', 'never', 'false', 'true', 'static'], true);
    }

    public function __toString(): string
    {
        $n = $this->getName();
        return $this->allowsNull() && !in_array(strtolower($n), ['mixed', 'null'], true) ? "?$n" : $n;
    }
}
