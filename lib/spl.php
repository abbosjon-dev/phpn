<?php
// SPL data structures and iterators, written in PHP. Added to a program (module 'spl' in src/Driver.php) when its
// source — or a package it uses — mentions one of these classes.

interface OuterIterator extends Iterator {}
interface SeekableIterator extends Iterator {}

class ArrayIterator implements SeekableIterator, ArrayAccess, Countable
{
    public const STD_PROP_LIST = 1;
    public const ARRAY_AS_PROPS = 2;

    private array $storage;
    private array $keys = [];
    private int $pos = 0;
    private int $flags;

    public function __construct(array|object $array = [], int $flags = 0)
    {
        $this->storage = is_array($array) ? $array : get_object_vars($array);
        $this->keys = array_keys($this->storage);
        $this->flags = $flags;
    }

    public function current(): mixed
    {
        return $this->pos < count($this->keys) ? $this->storage[$this->keys[$this->pos]] : null;
    }

    public function key(): string|int|null
    {
        return $this->keys[$this->pos] ?? null;
    }

    public function next(): void
    {
        $this->pos++;
    }

    public function rewind(): void
    {
        $this->keys = array_keys($this->storage);
        $this->pos = 0;
    }

    public function valid(): bool
    {
        return $this->pos < count($this->keys);
    }

    public function seek(int $offset): void
    {
        if ($offset < 0 || $offset >= count($this->storage)) {
            throw new OutOfBoundsException("Seek position $offset is out of range");
        }
        $this->keys = array_keys($this->storage);
        $this->pos = $offset;
    }

    public function offsetExists(mixed $key): bool
    {
        return isset($this->storage[$key]);
    }

    public function offsetGet(mixed $key): mixed
    {
        return $this->storage[$key] ?? null;
    }

    public function offsetSet(mixed $key, mixed $value): void
    {
        if ($key === null) {
            $this->storage[] = $value;
        } else {
            $this->storage[$key] = $value;
        }
        $this->keys = array_keys($this->storage);
    }

    public function offsetUnset(mixed $key): void
    {
        unset($this->storage[$key]);
        $this->keys = array_keys($this->storage);
    }

    public function append(mixed $value): void
    {
        $this->offsetSet(null, $value);
    }

    public function count(): int
    {
        return count($this->storage);
    }

    public function getArrayCopy(): array
    {
        return $this->storage;
    }

    public function getFlags(): int
    {
        return $this->flags;
    }

    public function setFlags(int $flags): void
    {
        $this->flags = $flags;
    }

    public function asort(int $flags = SORT_REGULAR): bool
    {
        asort($this->storage, $flags);
        $this->keys = array_keys($this->storage);
        return true;
    }

    public function ksort(int $flags = SORT_REGULAR): bool
    {
        ksort($this->storage, $flags);
        $this->keys = array_keys($this->storage);
        return true;
    }

    public function uasort(callable $callback): bool
    {
        uasort($this->storage, $callback);
        $this->keys = array_keys($this->storage);
        return true;
    }

    public function uksort(callable $callback): bool
    {
        uksort($this->storage, $callback);
        $this->keys = array_keys($this->storage);
        return true;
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

class ArrayObject implements IteratorAggregate, ArrayAccess, Countable
{
    public const STD_PROP_LIST = 1;
    public const ARRAY_AS_PROPS = 2;

    private array $storage;

    public function __construct(array|object $array = [], private int $flags = 0, private string $iteratorClass = ArrayIterator::class)
    {
        $this->storage = is_array($array) ? $array : get_object_vars($array);
    }

    public function getIterator(): Iterator
    {
        return new ArrayIterator($this->storage);
    }

    public function offsetExists(mixed $key): bool
    {
        return isset($this->storage[$key]);
    }

    public function offsetGet(mixed $key): mixed
    {
        return $this->storage[$key] ?? null;
    }

    public function offsetSet(mixed $key, mixed $value): void
    {
        if ($key === null) {
            $this->storage[] = $value;
        } else {
            $this->storage[$key] = $value;
        }
    }

    public function offsetUnset(mixed $key): void
    {
        unset($this->storage[$key]);
    }

    public function append(mixed $value): void
    {
        $this->storage[] = $value;
    }

    public function count(): int
    {
        return count($this->storage);
    }

    public function getArrayCopy(): array
    {
        return $this->storage;
    }

    public function exchangeArray(array|object $array): array
    {
        $old = $this->storage;
        $this->storage = is_array($array) ? $array : get_object_vars($array);
        return $old;
    }

    public function getFlags(): int
    {
        return $this->flags;
    }

    public function setFlags(int $flags): void
    {
        $this->flags = $flags;
    }

    public function asort(int $flags = SORT_REGULAR): bool
    {
        return asort($this->storage, $flags);
    }

    public function ksort(int $flags = SORT_REGULAR): bool
    {
        return ksort($this->storage, $flags);
    }

    public function uasort(callable $callback): bool
    {
        return uasort($this->storage, $callback);
    }

    public function uksort(callable $callback): bool
    {
        return uksort($this->storage, $callback);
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

    public function offsetSet(mixed $object, mixed $info): void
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
