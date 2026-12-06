<?php
// WeakMap and WeakReference, written in PHP (module 'weak' in src/Driver.php). phpn's garbage collector has no weak
// references: the objects used as keys / referenced stay alive as long as the map or the WeakReference does, so
// entries are never removed on their own (count() and iteration include objects PHP would already have freed).

final class WeakMap implements ArrayAccess, Countable, IteratorAggregate
{
    /** @var array<int, object> */
    private array $keys = [];
    /** @var array<int, mixed> */
    private array $values = [];

    public function offsetExists($object): bool
    {
        return isset($this->values[self::id($object)]);
    }

    public function offsetGet($object): mixed
    {
        $id = self::id($object);
        if (!array_key_exists($id, $this->values)) {
            throw new Error('Object ' . get_class($object) . '#' . $id . ' not contained in WeakMap');
        }
        return $this->values[$id];
    }

    public function offsetSet($object, mixed $value): void
    {
        $id = self::id($object);
        $this->keys[$id] = $object;
        $this->values[$id] = $value;
    }

    public function offsetUnset($object): void
    {
        $id = self::id($object);
        unset($this->keys[$id], $this->values[$id]);
    }

    public function count(): int
    {
        return count($this->values);
    }

    public function getIterator(): Iterator
    {
        foreach ($this->values as $id => $v) {
            yield $this->keys[$id] => $v;
        }
    }

    private static function id(mixed $object): int
    {
        if (!is_object($object)) {
            throw new TypeError('WeakMap key must be an object');
        }
        return spl_object_id($object);
    }
}

final class WeakReference
{
    private function __construct(private object $object)
    {
    }

    public static function create(object $object): WeakReference
    {
        return new WeakReference($object);
    }

    public function get(): ?object
    {
        return $this->object;
    }
}
