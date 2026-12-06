<?php
// A small part of PHP's Reflection API, written in PHP on top of the class functions of the runtime: what libraries
// use most (class relations, instantiation, property visibility). Added when the program or a package mentions
// ReflectionClass / ReflectionProperty / ReflectionObject (module 'reflection' in src/Driver.php).

class ReflectionException extends Exception {}

class ReflectionClass implements Stringable
{
    public string $name;

    public function __construct(object|string $objectOrClass)
    {
        if (is_object($objectOrClass)) {
            $this->name = get_class($objectOrClass);
            return;
        }
        $n = ltrim($objectOrClass, '\\');
        if (!class_exists($n) && !interface_exists($n)) {
            throw new ReflectionException("Class \"$n\" does not exist", -1);
        }
        $this->name = $n;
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

    public function hasMethod(string $name): bool
    {
        return method_exists($this->name, $name);
    }

    public function hasProperty(string $name): bool
    {
        return property_exists($this->name, $name);
    }

    public function getProperty(string $name): ReflectionProperty
    {
        return new ReflectionProperty($this->name, $name);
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
    public function __construct(object $object)
    {
        parent::__construct($object);
    }
}

class ReflectionProperty implements Stringable
{
    public string $name;
    public string $class;
    private ?object $object;

    public function __construct(object|string $class, string $property)
    {
        $this->object = is_object($class) ? $class : null;
        $this->class = is_object($class) ? get_class($class) : ltrim($class, '\\');
        if (!property_exists($this->object ?? $this->class, $property)) {
            throw new ReflectionException("Property {$this->class}::\$$property does not exist");
        }
        $this->name = $property;
    }

    public function getName(): string
    {
        return $this->name;
    }

    /** public: visible from outside the class (this class is outside every user class) */
    public function isPublic(): bool
    {
        if ($this->object !== null && array_key_exists($this->name, get_object_vars($this->object))) {
            return true;
        }
        return array_key_exists($this->name, get_class_vars($this->class));
    }

    public function isPrivate(): bool
    {
        return !$this->isPublic();
    }

    public function isProtected(): bool
    {
        return false;
    }

    public function getValue(?object $object = null): mixed
    {
        $o = $object ?? $this->object;
        $n = $this->name;
        return $o->$n;
    }

    public function setValue(mixed $objectOrValue, mixed $value = null): void
    {
        $n = $this->name;
        $objectOrValue->$n = $value;
    }

    public function setAccessible(bool $accessible): void
    {
    }

    public function __toString(): string
    {
        return "Property [ public \${$this->name} ]\n";
    }
}
