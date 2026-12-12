<?php
// SPL data structures and iterators, written in PHP. Added to a program (module 'spl' in src/Driver.php) when its
// source — or a package it uses — mentions one of these classes.

interface OuterIterator extends Iterator {}
interface SeekableIterator extends Iterator {}

/**
 * The elements of ArrayObject and ArrayIterator (PHP's ext/spl/spl_array.c): an array, the properties of an object, or
 * the elements of another ArrayObject / ArrayIterator (an iterator made by ArrayObject::getIterator() works on the
 * object's own elements). var_dump() shows them as the private property "storage"; (array), var_export() and
 * json_encode() see the elements unless STD_PROP_LIST is set.
 */
trait __PhpnSplArray
{
    /** @var array|object the elements, a plain object whose properties they are, or another ArrayObject/ArrayIterator */
    private mixed $__phpn_st = [];
    private int $__phpn_fl = 0;
    private bool $__phpn_other = false;
    private int $__phpn_sorting = 0;

    /** the slot that holds the elements of $o (an ArrayObject or ArrayIterator of this class), by reference */
    public static function &__phpn_slot(self $o): mixed
    {
        if ($o->__phpn_other) {
            $inner = $o->__phpn_st;
            if ($inner instanceof ArrayIterator) {
                return ArrayIterator::__phpn_slot($inner);
            }
            return ArrayObject::__phpn_slot($inner);
        }
        return $o->__phpn_st;
    }

    private function &__phpn_a(): mixed
    {
        if ($this->__phpn_other) {
            return self::__phpn_slot($this);
        }
        return $this->__phpn_st;
    }

    private function __phpn_set(array|object $array, string $who, bool $justArray = false): void
    {
        if ($this->__phpn_sorting > 0) {
            throw new Error('Modification of ArrayObject during sorting is prohibited');
        }
        if (is_array($array)) {
            $this->__phpn_st = $array;
            $this->__phpn_other = false;
            return;
        }
        __deprecated_caller("$who(): Using an object as a backing array for "
            . ($this instanceof ArrayIterator ? 'ArrayIterator' : 'ArrayObject')
            . ' is deprecated, as it allows violating class constraints and invariants');
        if ($array instanceof ArrayObject || $array instanceof ArrayIterator) {
            if ($array === $this) {
                $this->__phpn_st = [];
                $this->__phpn_other = false;
                return;
            }
            if ($justArray) {
                $this->__phpn_fl = $array->__phpn_flags();
            }
            $this->__phpn_st = $array;
            $this->__phpn_other = true;
            return;
        }
        if ($array instanceof Closure || $array instanceof Generator) {
            throw new InvalidArgumentException('Overloaded object of type ' . get_class($array) . ' is not compatible with ' . static::class);
        }
        if ($array instanceof UnitEnum) {
            throw new InvalidArgumentException('Enums are not compatible with ' . static::class);
        }
        $this->__phpn_st = $array;
        $this->__phpn_other = false;
    }

    /** the flags without the internal ones (for __phpn_set() of another object) */
    public function __phpn_flags(): int
    {
        return $this->__phpn_fl;
    }

    /** an offset as a key of the elements, with PHP's errors for the types that cannot be one */
    private function __phpn_key(mixed $key, string $what = 'access'): int|string
    {
        if (is_int($key) || is_string($key)) {
            return $key;
        }
        if ($key === null) {
            __deprecated_caller('Using null as an array offset is deprecated, use an empty string instead');
            return '';
        }
        if (is_float($key) && is_finite($key) && (float)(int)$key !== $key) {
            __deprecated_caller('Implicit conversion from float ' . var_export($key, true) . ' to int loses precision');
        }
        if (is_float($key) || is_bool($key)) {
            return (int)$key;
        }
        if (is_resource($key)) {
            __warn_caller('Resource ID#' . get_resource_id($key) . ' used as offset, casting to integer (' . get_resource_id($key) . ')');
            return get_resource_id($key);
        }
        $t = is_object($key) ? get_class($key) : get_debug_type($key);
        if ($what === 'isset') {
            throw new TypeError("Cannot access offset of type $t in isset or empty");
        }
        throw new TypeError('Cannot ' . ($what === 'unset' ? 'unset' : 'access') . " offset of type $t on " . static::class);
    }

    private static function __phpn_undef(int|string $k): void
    {
        __warn_caller(is_int($k) ? "Undefined array key $k" : "Undefined array key \"$k\"");
    }

    /** the properties of a backing object that are elements: PHP skips the private and protected ones (mangled names) */
    private static function __phpn_props(object $o): array
    {
        $r = [];
        foreach (get_mangled_object_vars($o) as $k => $v) {
            if (!is_string($k) || $k === '' || $k[0] !== "\0") {
                $r[$k] = $v;
            }
        }
        return $r;
    }

    /** the keys an iteration visits */
    private function __phpn_iterKeys(): array
    {
        $a = &$this->__phpn_a();
        return array_keys(is_object($a) ? self::__phpn_props($a) : $a);
    }

    public function offsetExists(mixed $key): bool
    {
        $k = $this->__phpn_key($key, 'isset');
        $a = &$this->__phpn_a();
        if (is_object($a)) {
            return array_key_exists($k, self::__phpn_props($a));
        }
        return array_key_exists($k, $a);
    }

    /** isset($obj[$key]): the element exists and is not null (a subclass's offsetExists() decides first) */
    public function __phpn_isset_dim(mixed $key): bool
    {
        if (static::class !== self::class && !$this->offsetExists($key)) {
            return false;
        }
        $k = $this->__phpn_key($key, 'isset');
        $a = &$this->__phpn_a();
        if (is_object($a)) {
            return isset($a->{$k});
        }
        return isset($a[$k]);
    }

    public function offsetGet(mixed $key): mixed
    {
        $k = $this->__phpn_key($key);
        $a = &$this->__phpn_a();
        if (is_object($a)) {
            $vars = self::__phpn_props($a);
            if (!array_key_exists($k, $vars)) {
                self::__phpn_undef($k);
                return null;
            }
            return $vars[$k];
        }
        if (!array_key_exists($k, $a)) {
            self::__phpn_undef($k);
            return null;
        }
        return $a[$k];
    }

    public function offsetSet(mixed $key, mixed $value): void
    {
        if ($this->__phpn_sorting > 0) {
            throw new Error('Modification of ArrayObject during sorting is prohibited');
        }
        $a = &$this->__phpn_a();
        if ($key === null) {
            if (is_object($a)) {
                throw new Error('Cannot append properties to objects, use ' . static::class . '::offsetSet() instead');
            }
            $a[] = $value;
            return;
        }
        $k = $this->__phpn_key($key);
        if (is_object($a)) {
            @$a->{$k} = $value; // PHP writes to the property table: no dynamic-property deprecation
            return;
        }
        $a[$k] = $value;
    }

    public function offsetUnset(mixed $key): void
    {
        if ($this->__phpn_sorting > 0) {
            throw new Error('Modification of ArrayObject during sorting is prohibited');
        }
        $k = $this->__phpn_key($key, 'unset');
        $a = &$this->__phpn_a();
        if (is_object($a)) {
            unset($a->{$k});
            return;
        }
        unset($a[$k]);
    }

    public function append(mixed $value): void
    {
        $a = &$this->__phpn_a();
        if (is_object($a)) {
            throw new Error('Cannot append properties to objects, use ' . static::class . '::offsetSet() instead');
        }
        $this->offsetSet(null, $value);
    }

    public function getArrayCopy(): array
    {
        $a = &$this->__phpn_a();
        return is_object($a) ? get_mangled_object_vars($a) : $a;
    }

    public function count(): int
    {
        $a = &$this->__phpn_a();
        return is_object($a) ? count(self::__phpn_props($a)) : count($a);
    }

    public function __phpn_getFlags(): int
    {
        return $this->__phpn_fl;
    }

    public function __phpn_setFlags(int $flags): void
    {
        $this->__phpn_fl = $flags;
    }

    /** asort() & co. on the elements; the elements cannot be changed while they are sorted */
    private function __phpn_sort(string $fn, mixed ...$args): true
    {
        $a = &$this->__phpn_a();
        $this->__phpn_sorting++;
        try {
            if (is_object($a)) {
                $vars = self::__phpn_props($a);
                self::__phpn_sortArr($fn, $vars, $args);
                foreach (array_keys(self::__phpn_props($a)) as $k) {
                    unset($a->{$k});
                }
                foreach ($vars as $k => $v) {
                    $a->{$k} = $v;
                }
            } else {
                $copy = $a;
                self::__phpn_sortArr($fn, $copy, $args);
                $a = $copy;
            }
        } finally {
            $this->__phpn_sorting--;
        }
        return true;
    }

    private static function __phpn_sortArr(string $fn, array &$arr, array $args): void
    {
        if (($fn === 'uasort' || $fn === 'uksort') && !is_callable($args[0])) {
            $cb = $args[0];
            $why = is_string($cb) ? (str_contains($cb, '::') ? 'class "' . strstr($cb, '::', true) . '" not found'
                    : "function \"$cb\" not found or invalid function name")
                : (is_array($cb) ? (count($cb) === 2 ? 'first array member is not a valid class name or object'
                    : 'array callback must have exactly two members') : 'no array or string given');
            throw new TypeError("$fn(): Argument #2 (\$callback) must be a valid callback, $why");
        }
        match ($fn) {
            'asort' => asort($arr, $args[0]),
            'ksort' => ksort($arr, $args[0]),
            'uasort' => uasort($arr, $args[0]),
            'uksort' => uksort($arr, $args[0]),
            'natsort' => natsort($arr),
            'natcasesort' => natcasesort($arr),
        };
    }

    public function __phpn_asort(int $flags = SORT_REGULAR): true { return $this->__phpn_sort('asort', $flags); }
    public function __phpn_ksort(int $flags = SORT_REGULAR): true { return $this->__phpn_sort('ksort', $flags); }
    public function __phpn_uasort(mixed $callback): true { return $this->__phpn_sort('uasort', $callback); }
    public function __phpn_uksort(mixed $callback): true { return $this->__phpn_sort('uksort', $callback); }
    public function __phpn_natsort(): true { return $this->__phpn_sort('natsort'); }
    public function __phpn_natcasesort(): true { return $this->__phpn_sort('natcasesort'); }

    /** the members (properties) of the object, by their mangled names, without phpn's own fields */
    private function __phpn_members(): array
    {
        $m = get_mangled_object_vars($this);
        foreach (["\0ArrayObject\0__phpn_st", "\0ArrayObject\0__phpn_fl", "\0ArrayObject\0__phpn_other", "\0ArrayObject\0__phpn_sorting",
            "\0ArrayObject\0__phpn_iter", "\0ArrayIterator\0__phpn_st", "\0ArrayIterator\0__phpn_fl", "\0ArrayIterator\0__phpn_other",
            "\0ArrayIterator\0__phpn_sorting", "\0ArrayIterator\0__phpn_keys", "\0ArrayIterator\0__phpn_pos"] as $k) {
            unset($m[$k]);
        }
        return $m;
    }

    public function __debugInfo(): array
    {
        $m = $this->__phpn_members();
        $m["\0" . ($this instanceof ArrayIterator ? 'ArrayIterator' : 'ArrayObject') . "\0storage"] = $this->__phpn_st;
        return $m;
    }

    /** (array), var_export(), json_encode(): the elements, or the properties with STD_PROP_LIST */
    public function __phpn_props_for(): ?array
    {
        if ($this->__phpn_fl & self::STD_PROP_LIST) {
            return $this->__phpn_members();
        }
        return $this->getArrayCopy();
    }

    public function __get(string $name): mixed
    {
        if ($this->__phpn_fl & self::ARRAY_AS_PROPS) {
            return $this->offsetGet($name);
        }
        $this->__phpn_inaccessible($name);
        __warn_caller('Undefined property: ' . static::class . '::$' . $name);
        return null;
    }

    /** a declared property the caller cannot see: PHP's error (a class written in C has no __get() to fall back to) */
    private function __phpn_inaccessible(string $name): void
    {
        foreach (get_mangled_object_vars($this) as $k => $_) {
            if (is_string($k) && strlen($k) > 2 && $k[0] === "\0" && substr($k, strrpos($k, "\0") + 1) === $name) {
                throw new Error('Cannot access ' . ($k[1] === '*' ? 'protected' : 'private') . ' property ' . static::class . '::$' . $name);
            }
        }
    }

    public function __set(string $name, mixed $value): void
    {
        if ($this->__phpn_fl & self::ARRAY_AS_PROPS) {
            $this->offsetSet($name, $value);
            return;
        }
        $this->__phpn_inaccessible($name);
        $this->$name = $value;
    }

    public function __isset(string $name): bool
    {
        if ($this->__phpn_fl & self::ARRAY_AS_PROPS) {
            return $this->__phpn_isset_dim($name);
        }
        return false;
    }

    public function __unset(string $name): void
    {
        if ($this->__phpn_fl & self::ARRAY_AS_PROPS) {
            $this->offsetUnset($name);
        }
    }

    public function __phpn_serialize(bool $withIterator): array
    {
        $r = [$this->__phpn_fl & 0x0100FFFF, $this->__phpn_st, $this->__phpn_publicMembers()];
        if ($withIterator) {
            $r[] = $this->__phpn_iter === ArrayIterator::class ? null : $this->__phpn_iter;
        } else {
            $r[] = null;
        }
        return $r;
    }

    /** the members as serialize() writes them */
    private function __phpn_publicMembers(): array
    {
        return $this->__phpn_members();
    }

    public function __unserialize(array $data): void
    {
        $flags = $data[0] ?? null;
        $storage = array_key_exists(1, $data) ? $data[1] : null;
        $members = $data[2] ?? null;
        $iter = $data[3] ?? null;
        if (!is_int($flags) || !array_key_exists(1, $data) || !is_array($members) || ($iter !== null && !is_string($iter))) {
            throw new UnexpectedValueException('Incomplete or ill-typed serialization data');
        }
        $this->__phpn_fl = $flags & 0x0100FFFF;
        if (!is_array($storage) && !is_object($storage)) {
            throw new InvalidArgumentException('Passed variable is not an array or object');
        }
        $this->__phpn_set($storage, static::class . '::__unserialize', true);
        foreach ($members as $k => $v) {
            $this->$k = $v;
        }
        if ($this instanceof ArrayObject && is_string($iter)) {
            if (!class_exists($iter)) {
                throw new UnexpectedValueException("Cannot deserialize ArrayObject with iterator class '$iter'; no such class exists");
            }
            if (!is_a($iter, ArrayIterator::class, true)) {
                throw new UnexpectedValueException("Cannot deserialize ArrayObject with iterator class '$iter'; this class is not derived from ArrayIterator");
            }
            $this->__phpn_iter = $iter;
        }
    }

    /** the old Serializable format: x:i:FLAGS;STORAGE;m:MEMBERS */
    public function __phpn_serializeOld(): string
    {
        return 'x:' . serialize($this->__phpn_fl & 0x0100FFFF) . serialize($this->__phpn_st) . ';m:' . serialize($this->__phpn_members());
    }

    public function __phpn_unserializeOld(string $data): void
    {
        if ($data === '') {
            return;
        }
        if ($this->__phpn_sorting > 0) {
            throw new Error('Modification of ArrayObject during sorting is prohibited');
        }
        $len = strlen($data);
        $fail = fn (int $at) => new UnexpectedValueException("Error at offset $at of $len bytes");
        if (!str_starts_with($data, 'x:')) {
            throw $fail($data[0] === 'x' ? 1 : 0);
        }
        if (!preg_match('/\Gi:(-?\d+);/', $data, $m, 0, 2)) {
            throw $fail(2);
        }
        $flags = (int)$m[1];
        $p = 2 + strlen($m[0]);
        $rest = substr($data, $p);
        $mpos = strrpos($rest, ';m:');
        if ($mpos === false) {
            throw $fail($p);
        }
        $storage = @unserialize(substr($rest, 0, $mpos));
        if (!is_array($storage) && !is_object($storage)) {
            throw $fail($p);
        }
        $members = @unserialize(substr($rest, $mpos + 3));
        if (!is_array($members)) {
            throw $fail($p + $mpos + 3);
        }
        $this->__phpn_fl = $flags & 0x0100FFFF;
        if (is_array($storage)) {
            $this->__phpn_st = $storage;
            $this->__phpn_other = false;
        } else {
            $this->__phpn_set($storage, static::class . '::unserialize', true);
        }
        foreach ($members as $k => $v) {
            $this->$k = $v;
        }
    }
}

class ArrayIterator implements SeekableIterator, ArrayAccess, Serializable, Countable
{
    use __PhpnSplArray;

    public const STD_PROP_LIST = 1;
    public const ARRAY_AS_PROPS = 2;

    /** @var list<int|string> the keys at the last rewind (refreshed when the elements change) */
    private array $__phpn_keys = [];
    private int $__phpn_pos = 0;

    public function __construct(array|object $array = [], int $flags = 0)
    {
        $this->__phpn_fl = $flags;
        $this->__phpn_set($array, 'ArrayIterator::__construct');
        $this->__phpn_keys = $this->__phpn_iterKeys();
    }

    /** ArrayObject::getIterator(): an iterator over the elements of $ao (no constructor, no deprecation) */
    public static function __phpn_over(string $class, ArrayObject $ao): ArrayIterator
    {
        $it = __new_without_ctor($class);
        $it->__phpn_st = $ao;
        $it->__phpn_other = true;
        $it->__phpn_fl = $ao->__phpn_flags() & ~ArrayObject::STD_PROP_LIST;
        $it->__phpn_keys = $it->__phpn_iterKeys();
        return $it;
    }

    /** the keys, refreshed when elements were added or removed since the last look */
    private function __phpn_sync(): void
    {
        $keys = $this->__phpn_iterKeys();
        if ($keys === $this->__phpn_keys) {
            return;
        }
        // keep the position on the current key when it still exists (an element added or removed elsewhere)
        $cur = $this->__phpn_keys[$this->__phpn_pos] ?? null;
        $this->__phpn_keys = $keys;
        if ($cur !== null) {
            $i = array_search($cur, $keys, true);
            if ($i !== false) {
                $this->__phpn_pos = $i;
            }
        }
    }

    public function current(): mixed
    {
        $this->__phpn_sync();
        if (!array_key_exists($this->__phpn_pos, $this->__phpn_keys)) {
            return null;
        }
        $a = &$this->__phpn_a();
        $k = $this->__phpn_keys[$this->__phpn_pos];
        return is_object($a) ? self::__phpn_props($a)[$k] : $a[$k];
    }

    public function key(): string|int|null
    {
        $this->__phpn_sync();
        return $this->__phpn_keys[$this->__phpn_pos] ?? null;
    }

    public function next(): void
    {
        $this->__phpn_sync();
        $this->__phpn_pos++;
    }

    public function rewind(): void
    {
        $this->__phpn_keys = $this->__phpn_iterKeys();
        $this->__phpn_pos = 0;
    }

    public function valid(): bool
    {
        $this->__phpn_sync();
        return $this->__phpn_pos < count($this->__phpn_keys);
    }

    public function seek(int $offset): void
    {
        $this->rewind();
        if ($offset < 0 || $offset >= count($this->__phpn_keys)) {
            throw new OutOfBoundsException("Seek position $offset is out of range");
        }
        $this->__phpn_pos = $offset;
    }

    public function offsetUnset(mixed $key): void
    {
        if ($this->__phpn_sorting > 0) {
            throw new Error('Modification of ArrayObject during sorting is prohibited');
        }
        $k = $this->__phpn_key($key, 'unset');
        // removing the current element moves the iterator on to the next one, as in PHP
        $this->__phpn_sync();
        $a = &$this->__phpn_a();
        if (is_object($a)) {
            unset($a->{$k});
        } else {
            unset($a[$k]);
        }
        $i = array_search($k, $this->__phpn_keys, true);
        if ($i !== false) {
            array_splice($this->__phpn_keys, $i, 1);
            if ($i < $this->__phpn_pos) {
                $this->__phpn_pos--;
            }
        }
    }

    #[\Deprecated(since: '8.6')]
    public function getFlags(): int { return $this->__phpn_getFlags(); }
    #[\Deprecated(since: '8.6')]
    public function setFlags(int $flags): void { $this->__phpn_setFlags($flags); }
    #[\Deprecated(since: '8.6')]
    public function asort(int $flags = SORT_REGULAR): true { $r = $this->__phpn_asort($flags); $this->rewind(); return $r; }
    #[\Deprecated(since: '8.6')]
    public function ksort(int $flags = SORT_REGULAR): true { $r = $this->__phpn_ksort($flags); $this->rewind(); return $r; }
    #[\Deprecated(since: '8.6')]
    public function uasort(callable $callback): true { $r = $this->__phpn_uasort($callback); $this->rewind(); return $r; }
    #[\Deprecated(since: '8.6')]
    public function uksort(callable $callback): true { $r = $this->__phpn_uksort($callback); $this->rewind(); return $r; }
    #[\Deprecated(since: '8.6')]
    public function natsort(): true { if (func_num_args()) { throw new ArgumentCountError('ArrayIterator::natsort() expects exactly 0 arguments, ' . func_num_args() . ' given'); } $r = $this->__phpn_natsort(); $this->rewind(); return $r; }
    #[\Deprecated(since: '8.6')]
    public function natcasesort(): true { if (func_num_args()) { throw new ArgumentCountError('ArrayIterator::natcasesort() expects exactly 0 arguments, ' . func_num_args() . ' given'); } $r = $this->__phpn_natcasesort(); $this->rewind(); return $r; }
    #[\Deprecated(since: '8.6')]
    public function serialize(): string { return $this->__phpn_serializeOld(); }
    #[\Deprecated(since: '8.6')]
    public function unserialize(string $data): void { $this->__phpn_unserializeOld($data); }

    public function __serialize(): array
    {
        return $this->__phpn_serialize(false);
    }
}

class ArrayObject implements IteratorAggregate, ArrayAccess, Serializable, Countable
{
    use __PhpnSplArray;

    public const STD_PROP_LIST = 1;
    public const ARRAY_AS_PROPS = 2;

    private string $__phpn_iter = ArrayIterator::class;

    public function __construct(array|object $array = [], int $flags = 0, string $iteratorClass = ArrayIterator::class)
    {
        if (func_num_args() > 3) {
            throw new ArgumentCountError('ArrayObject::__construct() expects at most 3 arguments, ' . func_num_args() . ' given');
        }
        if (!is_a($iteratorClass, ArrayIterator::class, true)) {
            throw new TypeError('ArrayObject::__construct(): Argument #3 ($iteratorClass) must be a class name derived from ArrayIterator, "'
                . $iteratorClass . '" given');
        }
        $this->__phpn_fl = $flags;
        $this->__phpn_set($array, 'ArrayObject::__construct');
        $this->__phpn_iter = $iteratorClass;
    }

    public function getIterator(): Iterator
    {
        return ArrayIterator::__phpn_over($this->__phpn_iter, $this);
    }

    public function exchangeArray(array|object $array): array
    {
        if ($this->__phpn_sorting > 0) {
            throw new Error('Modification of ArrayObject during sorting is prohibited');
        }
        $old = $this->getArrayCopy();
        $this->__phpn_set($array, 'ArrayObject::exchangeArray');
        return $old;
    }

    public function setIteratorClass(string $iteratorClass): void
    {
        if (!is_a($iteratorClass, ArrayIterator::class, true)) {
            throw new TypeError('ArrayObject::setIteratorClass(): Argument #1 ($iteratorClass) must be a class name derived from ArrayIterator, "'
                . $iteratorClass . '" given');
        }
        $this->__phpn_iter = $iteratorClass;
    }

    public function getIteratorClass(): string
    {
        return $this->__phpn_iter;
    }

    public function getFlags(): int { return $this->__phpn_getFlags(); }
    public function setFlags(int $flags): void { $this->__phpn_setFlags($flags); }
    public function asort(int $flags = SORT_REGULAR): true { return $this->__phpn_asort($flags); }
    public function ksort(int $flags = SORT_REGULAR): true { return $this->__phpn_ksort($flags); }
    public function uasort(mixed $callback): true { return $this->__phpn_uasort($callback); }
    public function uksort(mixed $callback): true { return $this->__phpn_uksort($callback); }
    public function natsort(): true { if (func_num_args()) { throw new ArgumentCountError('ArrayObject::natsort() expects exactly 0 arguments, ' . func_num_args() . ' given'); } return $this->__phpn_natsort(); }
    public function natcasesort(): true { if (func_num_args()) { throw new ArgumentCountError('ArrayObject::natcasesort() expects exactly 0 arguments, ' . func_num_args() . ' given'); } return $this->__phpn_natcasesort(); }
    public function serialize(): string { return $this->__phpn_serializeOld(); }
    public function unserialize(string $data): void { $this->__phpn_unserializeOld($data); }

    public function __serialize(): array
    {
        return $this->__phpn_serialize(true);
    }
}

class EmptyIterator implements Iterator
{
    public function current(): never
    {
        throw new BadMethodCallException('Accessing the value of an EmptyIterator');
    }

    public function key(): never
    {
        throw new BadMethodCallException('Accessing the key of an EmptyIterator');
    }

    public function next(): void
    {
    }

    public function rewind(): void
    {
    }

    public function valid(): bool
    {
        return false;
    }
}

class IteratorIterator implements OuterIterator
{
    private Iterator $inner;
    // as in PHP, the inner iterator's current element is fetched once after rewind()/next() (a stream-backed
    // iterator that reaches EOF while reading its last element still yields it)
    private bool $fetched = false;
    private mixed $curValue = null;
    private mixed $curKey = null;

    public function __construct(Traversable $iterator, ?string $class = null)
    {
        while ($iterator instanceof IteratorAggregate) {
            $iterator = $iterator->getIterator();
        }
        $this->inner = $iterator;
    }

    public function getInnerIterator(): ?Iterator
    {
        return $this->inner;
    }

    /** reads the inner iterator's current element (after it moved) */
    protected function fetchInner(): void
    {
        $this->fetched = $this->inner->valid();
        if ($this->fetched) {
            $this->curValue = $this->inner->current();
            $this->curKey = $this->inner->key();
        } else {
            $this->curValue = null;
            $this->curKey = null;
        }
    }

    public function current(): mixed
    {
        return $this->curValue;
    }

    public function key(): mixed
    {
        return $this->curKey;
    }

    public function next(): void
    {
        $this->inner->next();
        $this->fetchInner();
    }

    public function rewind(): void
    {
        $this->inner->rewind();
        $this->fetchInner();
    }

    public function valid(): bool
    {
        return $this->fetched;
    }
}

class SplObjectStorage implements Countable, SeekableIterator, ArrayAccess
{
    private array $objects = [];
    private array $data = [];
    private int $pos = 0;

    public function attach(object $object, mixed $info = null): void
    {
        $id = spl_object_id($object);
        $this->objects[$id] = $object;
        $this->data[$id] = $info;
    }

    public function detach(object $object): void
    {
        $id = spl_object_id($object);
        unset($this->objects[$id], $this->data[$id]);
    }

    public function contains(object $object): bool
    {
        return isset($this->objects[spl_object_id($object)]);
    }

    public function count(int $mode = COUNT_NORMAL): int
    {
        return count($this->objects);
    }

    public function getInfo(): mixed
    {
        $ids = array_keys($this->objects);
        return isset($ids[$this->pos]) ? $this->data[$ids[$this->pos]] : null;
    }

    public function setInfo(mixed $info): void
    {
        $ids = array_keys($this->objects);
        if (isset($ids[$this->pos])) {
            $this->data[$ids[$this->pos]] = $info;
        }
    }

    public function offsetExists(mixed $object): bool
    {
        return $this->contains($object);
    }

    public function offsetGet(mixed $object): mixed
    {
        $id = spl_object_id($object);
        if (!isset($this->objects[$id])) {
            throw new UnexpectedValueException('Object not found');
        }
        return $this->data[$id];
    }

    public function offsetSet(mixed $object, mixed $info = null): void
    {
        $this->attach($object, $info);
    }

    public function offsetUnset(mixed $object): void
    {
        $this->detach($object);
    }

    public function current(): object
    {
        $ids = array_keys($this->objects);
        if (!isset($ids[$this->pos])) {
            throw new RuntimeException('Called current() on invalid iterator');
        }
        return $this->objects[$ids[$this->pos]];
    }

    public function key(): int
    {
        return $this->pos;
    }

    public function next(): void
    {
        $this->pos++;
    }

    public function rewind(): void
    {
        $this->pos = 0;
    }

    public function valid(): bool
    {
        return $this->pos < count($this->objects);
    }

    /** PHP 8.4 */
    public function seek(int $offset): void
    {
        if ($offset < 0 || $offset >= count($this->objects)) {
            throw new OutOfBoundsException("Seek position $offset is out of range");
        }
        $this->pos = $offset;
    }
}
