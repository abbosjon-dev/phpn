<?php
// SPL data structures (SplDoublyLinkedList, SplStack, SplQueue, SplHeap, SplPriorityQueue, SplFixedArray) and the
// iterator classes (FilterIterator, LimitIterator, AppendIterator, RecursiveIteratorIterator, ...), written in PHP.
// Added to a program (module 'spl_ds' in src/Driver.php) when its source — or a package it uses — mentions one of them.

class SplDoublyLinkedList implements Iterator, Countable, ArrayAccess
{
    public const IT_MODE_LIFO = 2;
    public const IT_MODE_FIFO = 0;
    public const IT_MODE_DELETE = 1;
    public const IT_MODE_KEEP = 0;

    /** @var list<mixed> */
    protected array $items = [];
    private int $mode = 0;
    private int $pos = 0;

    public function add(int $index, mixed $value): void
    {
        if ($index < 0 || $index > count($this->items)) {
            throw new OutOfRangeException('SplDoublyLinkedList::add(): Argument #1 ($index) is out of range');
        }
        array_splice($this->items, $index, 0, [$value]);
    }

    public function pop(): mixed
    {
        if (!$this->items) {
            throw new RuntimeException("Can't pop from an empty datastructure");
        }
        return array_pop($this->items);
    }

    public function shift(): mixed
    {
        if (!$this->items) {
            throw new RuntimeException("Can't shift from an empty datastructure");
        }
        return array_shift($this->items);
    }

    public function push(mixed $value): void
    {
        $this->items[] = $value;
    }

    public function unshift(mixed $value): void
    {
        array_unshift($this->items, $value);
    }

    public function top(): mixed
    {
        if (!$this->items) {
            throw new RuntimeException("Can't peek at an empty datastructure");
        }
        return $this->items[count($this->items) - 1];
    }

    public function bottom(): mixed
    {
        if (!$this->items) {
            throw new RuntimeException("Can't peek at an empty datastructure");
        }
        return $this->items[0];
    }

    public function isEmpty(): bool
    {
        return !$this->items;
    }

    public function count(): int
    {
        return count($this->items);
    }

    public function setIteratorMode(int $mode): int
    {
        $this->mode = $mode;
        return $mode;
    }

    public function getIteratorMode(): int
    {
        return $this->mode;
    }

    public function offsetExists($index): bool
    {
        return is_numeric($index) && (int)$index >= 0 && (int)$index < count($this->items);
    }

    public function offsetGet($index): mixed
    {
        if (!is_numeric($index) || (int)$index < 0 || (int)$index >= count($this->items)) {
            throw new OutOfRangeException('SplDoublyLinkedList::offsetGet(): Argument #1 ($index) is out of range');
        }
        return $this->items[(int)$index];
    }

    public function offsetSet($index, mixed $value): void
    {
        if ($index === null) {
            $this->items[] = $value;
            return;
        }
        if (!is_numeric($index) || (int)$index < 0 || (int)$index >= count($this->items)) {
            throw new OutOfRangeException('SplDoublyLinkedList::offsetSet(): Argument #1 ($index) is out of range');
        }
        $this->items[(int)$index] = $value;
    }

    public function offsetUnset($index): void
    {
        if (!is_numeric($index) || (int)$index < 0 || (int)$index >= count($this->items)) {
            throw new OutOfRangeException('SplDoublyLinkedList::offsetUnset(): Argument #1 ($index) is out of range');
        }
        array_splice($this->items, (int)$index, 1);
    }

    public function rewind(): void
    {
        $this->pos = ($this->mode & self::IT_MODE_LIFO) ? count($this->items) - 1 : 0;
    }

    public function valid(): bool
    {
        return $this->pos >= 0 && $this->pos < count($this->items);
    }

    public function current(): mixed
    {
        return $this->items[$this->pos] ?? null;
    }

    public function key(): int
    {
        return $this->pos;
    }

    public function next(): void
    {
        if ($this->mode & self::IT_MODE_DELETE) {
            if ($this->mode & self::IT_MODE_LIFO) {
                array_pop($this->items);
                $this->pos = count($this->items) - 1;
            } else {
                array_shift($this->items);
            }
            return;
        }
        $this->pos += ($this->mode & self::IT_MODE_LIFO) ? -1 : 1;
    }

    public function prev(): void
    {
        $this->pos += ($this->mode & self::IT_MODE_LIFO) ? 1 : -1;
    }

    public function __serialize(): array
    {
        return [$this->mode, $this->items, []];
    }

    public function __unserialize(array $data): void
    {
        [$this->mode, $this->items] = $data;
    }

    public function __debugInfo(): array
    {
        return ['flags' => $this->mode, 'dllist' => $this->items];
    }
}

class SplQueue extends SplDoublyLinkedList
{
    public function enqueue(mixed $value): void
    {
        $this->push($value);
    }

    public function dequeue(): mixed
    {
        return $this->shift();
    }

    public function setIteratorMode(int $mode): int
    {
        if ($mode & self::IT_MODE_LIFO) {
            throw new RuntimeException('Iterators\' LIFO/FIFO modes for SplStack/SplQueue objects are frozen');
        }
        return parent::setIteratorMode($mode);
    }
}

class SplStack extends SplDoublyLinkedList
{
    public function __construct()
    {
        parent::setIteratorMode(self::IT_MODE_LIFO);
    }

    public function setIteratorMode(int $mode): int
    {
        if (!($mode & self::IT_MODE_LIFO)) {
            throw new RuntimeException('Iterators\' LIFO/FIFO modes for SplStack/SplQueue objects are frozen');
        }
        return parent::setIteratorMode($mode);
    }
}

abstract class SplHeap implements Iterator, Countable
{
    /** @var list<mixed> binary heap, the top at index 0 */
    private array $heap = [];
    private bool $corrupted = false;

    abstract protected function compare(mixed $value1, mixed $value2): int;

    public function insert(mixed $value): bool
    {
        $this->checkCorrupted();
        try {
            $this->heap = self::heapInsert($this->heap, $value, fn ($x, $y) => $this->compare($x, $y));
        } catch (Throwable $e) {
            $this->corrupted = true;
            throw $e;
        }
        return true;
    }

    public function extract(): mixed
    {
        $this->checkCorrupted();
        if (!$this->heap) {
            throw new RuntimeException("Can't extract from an empty heap");
        }
        $top = $this->heap[0];
        try {
            $this->heap = self::heapDeleteTop($this->heap, fn ($x, $y) => $this->compare($x, $y));
        } catch (Throwable $e) {
            $this->corrupted = true;
            throw $e;
        }
        return $top;
    }

    /** sift up, as PHP's spl_ptr_heap_insert() (the same order for equal elements) */
    public static function heapInsert(array $heap, mixed $elem, Closure $cmp): array
    {
        $i = count($heap);
        while ($i > 0 && $cmp($heap[($i - 1) >> 1], $elem) < 0) {
            $heap[$i] = $heap[($i - 1) >> 1];
            $i = ($i - 1) >> 1;
        }
        $heap[$i] = $elem;
        return $heap;
    }

    /** remove the top, as PHP's spl_ptr_heap_delete_top() */
    public static function heapDeleteTop(array $heap, Closure $cmp): array
    {
        $count = count($heap);
        $limit = intdiv($count - 1, 2);
        $bottom = $heap[$count - 1];
        $i = 0;
        while ($i < $limit) {
            $j = $i * 2 + 1;
            if ($j !== $count && $cmp($heap[$j + 1], $heap[$j]) > 0) {
                $j++;
            }
            if ($cmp($bottom, $heap[$j]) < 0) {
                $heap[$i] = $heap[$j];
            } else {
                break;
            }
            $i = $j;
        }
        $heap[$i] = $bottom;
        array_pop($heap);
        return $heap;
    }

    public function top(): mixed
    {
        $this->checkCorrupted();
        if (!$this->heap) {
            throw new RuntimeException("Can't peek at an empty heap");
        }
        return $this->heap[0];
    }

    public function isEmpty(): bool
    {
        return !$this->heap;
    }

    public function count(): int
    {
        return count($this->heap);
    }

    public function recoverFromCorruption(): bool
    {
        $this->corrupted = false;
        return true;
    }

    public function isCorrupted(): bool
    {
        return $this->corrupted;
    }

    private function checkCorrupted(): void
    {
        if ($this->corrupted) {
            throw new RuntimeException('Heap is corrupted, heap properties are no longer ensured.');
        }
    }

    public function rewind(): void
    {
    }

    public function valid(): bool
    {
        return (bool)$this->heap;
    }

    public function current(): mixed
    {
        return $this->heap[0] ?? null;
    }

    public function key(): int
    {
        return count($this->heap) - 1;
    }

    public function next(): void
    {
        if ($this->heap) {
            $this->extract();
        }
    }
}

class SplMinHeap extends SplHeap
{
    protected function compare(mixed $value1, mixed $value2): int
    {
        return $value2 <=> $value1;
    }
}

class SplMaxHeap extends SplHeap
{
    protected function compare(mixed $value1, mixed $value2): int
    {
        return $value1 <=> $value2;
    }
}

class SplPriorityQueue implements Iterator, Countable
{
    public const EXTR_DATA = 1;
    public const EXTR_PRIORITY = 2;
    public const EXTR_BOTH = 3;

    /** @var list<array{data: mixed, priority: mixed}> binary heap, the top at index 0 */
    private array $heap = [];
    private int $flags = self::EXTR_DATA;
    private bool $corrupted = false;

    public function compare(mixed $priority1, mixed $priority2): int
    {
        return $priority1 <=> $priority2;
    }

    public function insert(mixed $value, mixed $priority)
    {
        if ($this->corrupted) {
            throw new RuntimeException('Heap is corrupted, heap properties are no longer ensured.');
        }
        $this->heap = SplHeap::heapInsert($this->heap, ['data' => $value, 'priority' => $priority],
            fn ($x, $y) => $this->compare($x['priority'], $y['priority']));
        return true;
    }

    public function setExtractFlags(int $flags): int
    {
        if (($flags & self::EXTR_BOTH) === 0) {
            throw new RuntimeException('Must specify at least one extract flag');
        }
        $this->flags = $flags & self::EXTR_BOTH;
        return $this->flags;
    }

    public function getExtractFlags(): int
    {
        return $this->flags;
    }

    private function out(array $e): mixed
    {
        return match ($this->flags) {
            self::EXTR_DATA => $e['data'],
            self::EXTR_PRIORITY => $e['priority'],
            default => ['data' => $e['data'], 'priority' => $e['priority']],
        };
    }

    public function top(): mixed
    {
        if (!$this->heap) {
            throw new RuntimeException("Can't peek at an empty heap");
        }
        return $this->out($this->heap[0]);
    }

    public function extract(): mixed
    {
        if (!$this->heap) {
            throw new RuntimeException("Can't extract from an empty heap");
        }
        $top = $this->heap[0];
        $this->heap = SplHeap::heapDeleteTop($this->heap, fn ($x, $y) => $this->compare($x['priority'], $y['priority']));
        return $this->out($top);
    }

    public function isEmpty(): bool
    {
        return !$this->heap;
    }

    public function count(): int
    {
        return count($this->heap);
    }

    public function recoverFromCorruption(): bool
    {
        $this->corrupted = false;
        return true;
    }

    public function isCorrupted(): bool
    {
        return $this->corrupted;
    }

    public function rewind(): void
    {
    }

    public function valid(): bool
    {
        return (bool)$this->heap;
    }

    public function current(): mixed
    {
        return $this->heap ? $this->out($this->heap[0]) : null;
    }

    public function key(): int
    {
        return count($this->heap) - 1;
    }

    public function next(): void
    {
        if ($this->heap) {
            $this->extract();
        }
    }
}

class SplFixedArray implements IteratorAggregate, ArrayAccess, Countable, JsonSerializable
{
    private array $items = [];
    private int $size = 0;

    public function __construct(int $size = 0)
    {
        if ($size < 0) {
            throw new ValueError('SplFixedArray::__construct(): Argument #1 ($size) must be greater than or equal to 0');
        }
        $this->size = $size;
        $this->items = $size > 0 ? array_fill(0, $size, null) : [];
    }

    public static function fromArray(array $array, bool $preserveKeys = true): SplFixedArray
    {
        $out = new SplFixedArray();
        if (!$array) {
            return $out;
        }
        if ($preserveKeys) {
            foreach ($array as $k => $_) {
                if (!is_int($k) || $k < 0) {
                    throw new ValueError('array must contain only positive integer keys');
                }
            }
            $out->setSize(max(array_keys($array)) + 1);
            foreach ($array as $k => $v) {
                $out->items[$k] = $v;
            }
        } else {
            $out->items = array_values($array);
            $out->size = count($array);
        }
        return $out;
    }

    public function toArray(): array
    {
        return $this->items;
    }

    public function getSize(): int
    {
        return $this->size;
    }

    public function count(): int
    {
        return $this->size;
    }

    public function setSize(int $size)
    {
        if ($size < 0) {
            throw new ValueError('SplFixedArray::setSize(): Argument #1 ($size) must be greater than or equal to 0');
        }
        if ($size < $this->size) {
            $this->items = array_slice($this->items, 0, $size);
        } else {
            for ($i = $this->size; $i < $size; $i++) {
                $this->items[$i] = null;
            }
        }
        $this->size = $size;
        return true;
    }

    private function index($index, string $fn): int
    {
        if (is_string($index) && is_numeric($index)) {
            $index = (int)$index;
        } elseif (is_float($index) || is_bool($index)) {
            $index = (int)$index;
        }
        if (!is_int($index)) {
            throw new TypeError('Cannot access offset of type ' . get_debug_type($index) . ' on SplFixedArray');
        }
        if ($index < 0 || $index >= $this->size) {
            throw new OutOfBoundsException('Index invalid or out of range');
        }
        return $index;
    }

    public function offsetExists($index): bool
    {
        return is_numeric($index) && (int)$index >= 0 && (int)$index < $this->size && $this->items[(int)$index] !== null;
    }

    public function offsetGet($index): mixed
    {
        return $this->items[$this->index($index, 'offsetGet')];
    }

    public function offsetSet($index, mixed $value): void
    {
        if ($index === null) {
            throw new Error('[] operator not supported for SplFixedArray');
        }
        $this->items[$this->index($index, 'offsetSet')] = $value;
    }

    public function offsetUnset($index): void
    {
        $this->items[$this->index($index, 'offsetUnset')] = null;
    }

    public function getIterator(): Iterator
    {
        return new ArrayIterator($this->items);
    }

    public function jsonSerialize(): array
    {
        return $this->items;
    }

    public function __wakeup(): void
    {
    }
}

abstract class FilterIterator extends IteratorIterator
{
    abstract public function accept(): bool;

    public function __construct(Iterator $iterator)
    {
        parent::__construct($iterator);
    }

    public function rewind(): void
    {
        parent::rewind();
        $this->fetch();
    }

    public function next(): void
    {
        parent::next();
        $this->fetch();
    }

    private function fetch(): void
    {
        while (parent::valid() && !$this->accept()) {
            parent::next();
        }
    }
}

class CallbackFilterIterator extends FilterIterator
{
    private $callback;

    public function __construct(Iterator $iterator, callable $callback)
    {
        parent::__construct($iterator);
        $this->callback = $callback;
    }

    public function accept(): bool
    {
        return (bool)($this->callback)($this->current(), $this->key(), $this->getInnerIterator());
    }
}

interface RecursiveIterator extends Iterator
{
    public function hasChildren(): bool;

    public function getChildren(): ?RecursiveIterator;
}

abstract class RecursiveFilterIterator extends FilterIterator implements RecursiveIterator
{
    public function __construct(RecursiveIterator $iterator)
    {
        parent::__construct($iterator);
    }

    public function hasChildren(): bool
    {
        return $this->getInnerIterator()->hasChildren();
    }

    public function getChildren(): ?RecursiveIterator
    {
        return new static($this->getInnerIterator()->getChildren());
    }
}

class RecursiveCallbackFilterIterator extends CallbackFilterIterator implements RecursiveIterator
{
    private $cb;

    public function __construct(RecursiveIterator $iterator, callable $callback)
    {
        parent::__construct($iterator, $callback);
        $this->cb = $callback;
    }

    public function hasChildren(): bool
    {
        return $this->getInnerIterator()->hasChildren();
    }

    public function getChildren(): RecursiveCallbackFilterIterator
    {
        return new static($this->getInnerIterator()->getChildren(), $this->cb);
    }
}

class ParentIterator extends RecursiveFilterIterator
{
    public function accept(): bool
    {
        return $this->getInnerIterator()->hasChildren();
    }
}

class RecursiveArrayIterator extends ArrayIterator implements RecursiveIterator
{
    public const CHILD_ARRAYS_ONLY = 4;

    public function hasChildren(): bool
    {
        $c = $this->current();
        return is_array($c) || (is_object($c) && !($this->__phpn_getFlags() & self::CHILD_ARRAYS_ONLY));
    }

    public function getChildren(): ?RecursiveArrayIterator
    {
        return new static($this->current(), $this->__phpn_getFlags());
    }
}

class RecursiveIteratorIterator implements OuterIterator
{
    public const LEAVES_ONLY = 0;
    public const SELF_FIRST = 1;
    public const CHILD_FIRST = 2;
    public const CATCH_GET_CHILD = 16;

    /** @var list<RecursiveIterator> */
    private array $stack = [];
    /** @var list<bool> CHILD_FIRST: the parent of level i still has to be returned */
    private array $pendingParent = [];
    private RecursiveIterator $root;
    private int $maxDepth = -1;

    public function __construct(Traversable $iterator, private int $mode = self::LEAVES_ONLY, private int $flags = 0)
    {
        while ($iterator instanceof IteratorAggregate) {
            $iterator = $iterator->getIterator();
        }
        if (!$iterator instanceof RecursiveIterator) {
            throw new InvalidArgumentException('An instance of RecursiveIterator or IteratorAggregate creating it is required');
        }
        $this->root = $iterator;
    }

    public function rewind(): void
    {
        $this->root->rewind();
        $this->stack = [$this->root];
        $this->pendingParent = [false];
        $this->settle();
    }

    public function valid(): bool
    {
        $it = $this->stack[count($this->stack) - 1] ?? null;
        return $it !== null && ($it->valid() || $this->pendingParent[count($this->stack) - 1]);
    }

    public function key(): mixed
    {
        $d = count($this->stack) - 1;
        return $this->pendingParent[$d] ? $this->stack[$d - 1]->key() : $this->stack[$d]->key();
    }

    public function current(): mixed
    {
        $d = count($this->stack) - 1;
        return $this->pendingParent[$d] ? $this->stack[$d - 1]->current() : $this->stack[$d]->current();
    }

    public function next(): void
    {
        $d = count($this->stack) - 1;
        if ($this->pendingParent[$d]) {
            // CHILD_FIRST: the parent was returned after its children
            array_pop($this->stack);
            array_pop($this->pendingParent);
            $this->stack[$d - 1]->next();
            $this->settle();
            return;
        }
        $it = $this->stack[$d];
        if ($this->mode === self::SELF_FIRST && $it->valid() && $this->canDescend($it)) {
            $this->descend($it);
            $this->settle();
            return;
        }
        $it->next();
        $this->settle();
    }

    private function canDescend(RecursiveIterator $it): bool
    {
        return ($this->maxDepth < 0 || count($this->stack) - 1 < $this->maxDepth) && $this->callHasChildren();
    }

    private function descend(RecursiveIterator $it): void
    {
        $child = $this->callGetChildren();
        $child->rewind();
        $this->stack[] = $child;
        $this->pendingParent[] = false;
        $this->beginChildren();
    }

    /** move to the next element to return, at whatever depth */
    private function settle(): void
    {
        while (true) {
            $d = count($this->stack) - 1;
            $it = $this->stack[$d];
            if (!$it->valid()) {
                if ($d === 0) {
                    return;
                }
                $this->endChildren();
                if ($this->mode === self::CHILD_FIRST) {
                    $this->pendingParent[$d] = true;
                    return;
                }
                array_pop($this->stack);
                array_pop($this->pendingParent);
                $this->stack[$d - 1]->next();
                continue;
            }
            if ($this->canDescend($it)) {
                if ($this->mode === self::SELF_FIRST) {
                    return; // the parent first; next() descends
                }
                $this->descend($it);
                continue;
            }
            return;
        }
    }

    public function getDepth(): int
    {
        $d = count($this->stack) - 1;
        return $this->pendingParent[$d] ?? false ? $d - 1 : $d;
    }

    public function getSubIterator(?int $level = null): ?RecursiveIterator
    {
        return $this->stack[$level ?? count($this->stack) - 1] ?? null;
    }

    public function getInnerIterator(): RecursiveIterator
    {
        return $this->stack[count($this->stack) - 1] ?? $this->root;
    }

    public function setMaxDepth(int $maxDepth = -1): void
    {
        if ($maxDepth < -1) {
            throw new OutOfRangeException('RecursiveIteratorIterator::setMaxDepth(): Argument #1 ($maxDepth) must be greater than or equal to -1');
        }
        $this->maxDepth = $maxDepth;
    }

    public function getMaxDepth(): int|false
    {
        return $this->maxDepth < 0 ? false : $this->maxDepth;
    }

    public function callHasChildren(): bool
    {
        return $this->stack[count($this->stack) - 1]->hasChildren();
    }

    public function callGetChildren(): ?RecursiveIterator
    {
        return $this->stack[count($this->stack) - 1]->getChildren();
    }

    public function beginChildren(): void
    {
    }

    public function endChildren(): void
    {
    }
}

class LimitIterator extends IteratorIterator
{
    private int $pos = 0;

    public function __construct(Iterator $iterator, private int $offset = 0, private int $limit = -1)
    {
        if ($offset < 0) {
            throw new ValueError('LimitIterator::__construct(): Argument #2 ($offset) must be greater than or equal to 0');
        }
        if ($limit < -1) {
            throw new ValueError('LimitIterator::__construct(): Argument #3 ($limit) must be greater than or equal to -1');
        }
        parent::__construct($iterator);
    }

    public function rewind(): void
    {
        parent::rewind();
        $this->pos = 0;
        $this->seek($this->offset);
    }

    public function seek(int $offset): int
    {
        if ($offset < $this->offset) {
            throw new OutOfBoundsException("Cannot seek to $offset which is below the offset {$this->offset}");
        }
        if ($this->limit !== -1 && $offset >= $this->offset + $this->limit) {
            throw new OutOfBoundsException("Cannot seek to $offset which is behind offset {$this->offset} plus count {$this->limit}");
        }
        $inner = $this->getInnerIterator();
        if ($inner instanceof SeekableIterator && $offset !== $this->pos) {
            $inner->seek($offset);
            $this->pos = $offset;
            $this->fetchInner();
        } else {
            if ($offset < $this->pos) {
                parent::rewind();
                $this->pos = 0;
            }
            while ($this->pos < $offset && parent::valid()) {
                parent::next();
                $this->pos++;
            }
        }
        return $this->pos;
    }

    public function valid(): bool
    {
        return ($this->limit === -1 || $this->pos < $this->offset + $this->limit) && parent::valid();
    }

    public function next(): void
    {
        parent::next();
        $this->pos++;
    }

    public function getPosition(): int
    {
        return $this->pos;
    }
}

class InfiniteIterator extends IteratorIterator
{
    public function next(): void
    {
        parent::next();
        if (!parent::valid()) {
            parent::rewind();
        }
    }
}

class NoRewindIterator extends IteratorIterator
{
    public function rewind(): void
    {
    }

    // reads the inner iterator directly (as PHP does)
    public function valid(): bool
    {
        return $this->getInnerIterator()->valid();
    }

    public function current(): mixed
    {
        return $this->getInnerIterator()->current();
    }

    public function key(): mixed
    {
        return $this->getInnerIterator()->key();
    }

    public function next(): void
    {
        $this->getInnerIterator()->next();
    }
}

class AppendIterator extends IteratorIterator
{
    /** @var list<Iterator> */
    private array $iterators = [];
    private int $idx = 0;

    public function __construct()
    {
        parent::__construct(new EmptyIterator());
    }

    public function append(Iterator $iterator): void
    {
        $this->iterators[] = $iterator;
        if (count($this->iterators) === 1) {
            $this->idx = 0;
            $iterator->rewind();
            $this->skipEmpty();
        } elseif (!$this->valid()) {
            $this->skipEmpty();
        }
    }

    private function skipEmpty(): void
    {
        while ($this->idx < count($this->iterators) && !$this->iterators[$this->idx]->valid()) {
            $this->idx++;
            if ($this->idx < count($this->iterators)) {
                $this->iterators[$this->idx]->rewind();
            }
        }
    }

    public function getInnerIterator(): ?Iterator
    {
        return $this->iterators[$this->idx] ?? null;
    }

    public function getIteratorIndex(): ?int
    {
        return isset($this->iterators[$this->idx]) ? $this->idx : null;
    }

    public function getArrayIterator(): ArrayIterator
    {
        return new ArrayIterator($this->iterators);
    }

    public function rewind(): void
    {
        $this->idx = 0;
        if ($this->iterators) {
            $this->iterators[0]->rewind();
            $this->skipEmpty();
        }
    }

    public function valid(): bool
    {
        return isset($this->iterators[$this->idx]) && $this->iterators[$this->idx]->valid();
    }

    public function current(): mixed
    {
        return isset($this->iterators[$this->idx]) ? $this->iterators[$this->idx]->current() : null;
    }

    public function key(): mixed
    {
        return isset($this->iterators[$this->idx]) ? $this->iterators[$this->idx]->key() : null;
    }

    public function next(): void
    {
        if (!isset($this->iterators[$this->idx])) {
            return;
        }
        $this->iterators[$this->idx]->next();
        if (!$this->iterators[$this->idx]->valid()) {
            $this->idx++;
            if ($this->idx < count($this->iterators)) {
                $this->iterators[$this->idx]->rewind();
            }
            $this->skipEmpty();
        }
    }
}

class CachingIterator extends IteratorIterator implements ArrayAccess, Countable, Stringable
{
    public const CALL_TOSTRING = 1;
    public const CATCH_GET_CHILD = 16;
    public const TOSTRING_USE_KEY = 2;
    public const TOSTRING_USE_CURRENT = 4;
    public const TOSTRING_USE_INNER = 8;
    public const FULL_CACHE = 256;

    private mixed $curKey = null;
    private mixed $curValue = null;
    private bool $has = false;
    private array $cache = [];

    public function __construct(Iterator $iterator, private int $flags = self::CALL_TOSTRING)
    {
        parent::__construct($iterator);
    }

    private function fetch(): void
    {
        $this->has = parent::valid();
        if ($this->has) {
            $this->curKey = parent::key();
            $this->curValue = parent::current();
            if ($this->flags & self::FULL_CACHE) {
                $this->cache[$this->curKey] = $this->curValue;
            }
            parent::next();
        }
    }

    public function rewind(): void
    {
        parent::rewind();
        $this->cache = [];
        $this->fetch();
    }

    public function next(): void
    {
        $this->fetch();
    }

    public function valid(): bool
    {
        return $this->has;
    }

    public function current(): mixed
    {
        return $this->curValue;
    }

    public function key(): mixed
    {
        return $this->curKey;
    }

    public function hasNext(): bool
    {
        return parent::valid();
    }

    public function getCache(): array
    {
        if (!($this->flags & self::FULL_CACHE)) {
            throw new BadMethodCallException('CachingIterator does not use a full cache (see CachingIterator::__construct)');
        }
        return $this->cache;
    }

    public function getFlags(): int
    {
        return $this->flags;
    }

    public function setFlags(int $flags): void
    {
        $this->flags = $flags;
    }

    public function offsetGet($key): mixed
    {
        return $this->cache[$key] ?? null;
    }

    public function offsetSet($key, mixed $value): void
    {
        $this->cache[$key] = $value;
    }

    public function offsetExists($key): bool
    {
        return isset($this->cache[$key]);
    }

    public function offsetUnset($key): void
    {
        unset($this->cache[$key]);
    }

    public function count(): int
    {
        return count($this->cache);
    }

    public function __toString(): string
    {
        if ($this->flags & self::TOSTRING_USE_KEY) {
            return (string)$this->curKey;
        }
        return (string)$this->curValue;
    }
}

class MultipleIterator implements Iterator
{
    public const MIT_NEED_ANY = 0;
    public const MIT_NEED_ALL = 1;
    public const MIT_KEYS_NUMERIC = 0;
    public const MIT_KEYS_ASSOC = 2;

    /** @var list<array{0: Iterator, 1: string|int|null}> */
    private array $iterators = [];

    public function __construct(private int $flags = self::MIT_NEED_ALL | self::MIT_KEYS_NUMERIC)
    {
    }

    public function getFlags(): int
    {
        return $this->flags;
    }

    public function setFlags(int $flags): void
    {
        $this->flags = $flags;
    }

    public function attachIterator(Iterator $iterator, string|int|null $info = null): void
    {
        if (($this->flags & self::MIT_KEYS_ASSOC) && $info === null) {
            throw new InvalidArgumentException('Sub-Iterator is associated with NULL');
        }
        $this->iterators[] = [$iterator, $info];
    }

    public function countIterators(): int
    {
        return count($this->iterators);
    }

    public function rewind(): void
    {
        foreach ($this->iterators as [$it]) {
            $it->rewind();
        }
    }

    public function valid(): bool
    {
        if (!$this->iterators) {
            return false;
        }
        $any = false;
        $all = true;
        foreach ($this->iterators as [$it]) {
            $v = $it->valid();
            $any = $any || $v;
            $all = $all && $v;
        }
        return ($this->flags & self::MIT_NEED_ALL) ? $all : $any;
    }

    public function next(): void
    {
        foreach ($this->iterators as [$it]) {
            $it->next();
        }
    }

    private function collect(bool $keys): array
    {
        $out = [];
        foreach ($this->iterators as $i => [$it, $info]) {
            if ($it->valid()) {
                $v = $keys ? $it->key() : $it->current();
            } elseif ($this->flags & self::MIT_NEED_ALL) {
                throw new RuntimeException('Called ' . ($keys ? 'key' : 'current') . '() with non valid sub iterator');
            } else {
                $v = null;
            }
            $out[($this->flags & self::MIT_KEYS_ASSOC) ? $info : $i] = $v;
        }
        return $out;
    }

    public function current(): array
    {
        return $this->collect(false);
    }

    public function key(): array
    {
        return $this->collect(true);
    }
}
