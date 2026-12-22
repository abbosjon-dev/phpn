<?php
// phpn-test: compile-error
class A implements Iterator, IteratorAggregate {
    public function current(): mixed { return null; }
    public function key(): mixed { return null; }
    public function next(): void {}
    public function rewind(): void {}
    public function valid(): bool { return false; }
    public function getIterator(): Iterator { return $this; }
}
